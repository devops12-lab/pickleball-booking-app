<?php

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a venue with no plan yet answers with nothing instead of an error', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $venue = Tenant::factory()->create(['status' => 'active']);
    $owner = User::factory()->create(['account_status' => 'active']);
    TenantUser::factory()->owner()->create(['tenant_id' => $venue->id, 'user_id' => $owner->id]);

    $this->actingAs($owner)->getJson("/api/v1/clubs/{$venue->id}/subscription")
        ->assertOk()
        ->assertJsonPath('data', null)
        ->assertJsonPath('message', 'This club has no subscription yet.');
});

describe('paying for a plan with a missing detail', function (): void {
    beforeEach(function (): void {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->venue = Tenant::factory()->create(['status' => 'active']);
        $this->owner = User::factory()->create(['account_status' => 'active']);
        TenantUser::factory()->owner()->create(['tenant_id' => $this->venue->id, 'user_id' => $this->owner->id]);

        $this->plan = SubscriptionPlan::query()->create([
            'name' => 'Court Plan', 'slug' => 'court-plan', 'price' => 999, 'billing_interval' => 'monthly', 'is_active' => true,
        ]);
        $this->subscription = TenantSubscription::query()->create([
            'tenant_id' => $this->venue->id, 'subscription_plan_id' => $this->plan->id, 'status' => 'past_due',
            'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay(),
        ]);
    });

    test('choosing a plan names the field to fix', function (array $input, string $field, string $message): void {
        $this->actingAs($this->owner)->postJson("/api/v1/clubs/{$this->venue->id}/subscription/plan", $input)
            ->assertUnprocessable()
            ->assertJsonPath("errors.{$field}.0", $message);

        expect($this->subscription->fresh()->status)->toBe('past_due')
            ->and($this->subscription->invoices()->count())->toBe(0);
    })->with([
        'unknown plan' => [['plan_code' => 'nope'], 'plan_code', "Choose a plan that's offered."],
        'unknown term' => [['plan_code' => 'court-plan', 'billing_interval' => 'week'], 'billing_interval', 'Choose monthly or yearly billing.'],
        'unknown payment channel' => [['plan_code' => 'court-plan', 'payment_method' => 'nope'], 'payment_method', 'Choose one of the payment channels CourtFlex offers, or cash.'],
    ]);

    test('renewing names the field to fix', function (array $input, string $field, string $message): void {
        $this->subscription->update(['status' => 'active', 'ends_at' => now()->addDays(3)]);

        $this->actingAs($this->owner)->postJson("/api/v1/clubs/{$this->venue->id}/subscription/renew", $input)
            ->assertUnprocessable()
            ->assertJsonPath("errors.{$field}.0", $message);

        expect($this->subscription->invoices()->count())->toBe(0);
    })->with([
        'unknown term' => [['billing_interval' => 'week'], 'billing_interval', 'Choose monthly or yearly billing.'],
        'missing receipt number' => [['payment_method' => 'gcash'], 'reference', 'Enter the reference number from your receipt.'],
    ]);

    test('paying an invoice without a receipt number leaves it unpaid', function (): void {
        $invoice = SubscriptionInvoice::query()->create([
            'tenant_id' => $this->venue->id, 'tenant_subscription_id' => $this->subscription->id,
            'invoice_number' => 'INV-TEST-1', 'amount' => 999, 'status' => 'pending', 'due_at' => now()->addDays(2),
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/clubs/{$this->venue->id}/subscription/invoices/{$invoice->id}/pay", ['payment_method' => 'gcash'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.reference.0', 'Enter the reference number from your receipt.');

        expect($invoice->fresh())->status->toBe('pending')->payment_method->toBeNull();
    });
});
