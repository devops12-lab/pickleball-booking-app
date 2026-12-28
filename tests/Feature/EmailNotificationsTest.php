<?php

use App\Mail\CourtFlexMail;
use App\Models\Booking;
use App\Models\Court;
use App\Models\Feedback;
use App\Models\NotificationPreference;
use App\Models\PlayerProfile;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Mail\EmailSettingsService;
use App\Services\Mail\MailNotifier;
use App\Support\Compat\NotificationService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
    $this->withoutDefer();
    Mail::fake();
    app(EmailSettingsService::class)->save([
        'enabled' => true, 'host' => 'smtp.test', 'port' => 587, 'username' => '', 'encryption' => 'tls',
        'from_address' => 'support@courtflex.test', 'from_name' => 'CourtFlex',
    ]);
    $this->player = emailPlayer('Pia Santos');
});

function emailPlayer(string $name): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $name, 'visibility' => 'public']);

    return $user;
}

function mailsTo(User $user, ?string $subject = null): int
{
    return Mail::sent(CourtFlexMail::class, fn (CourtFlexMail $mail): bool => $mail->hasTo($user->email)
        && ($subject === null || $mail->subjectLine === $subject))->count();
}

function emailOwner(Tenant $venue): User
{
    $owner = User::factory()->create(['account_status' => 'active']);
    TenantUser::factory()->owner()->create(['tenant_id' => $venue->id, 'user_id' => $owner->id]);

    return $owner;
}

describe('the layout', function (): void {
    test('every email has the footer, a plain-text version and, when it applies, one-click unsubscribe', function (): void {
        $mail = new CourtFlexMail('Your booking is confirmed', ['Court 2 at 6 PM.'], 'https://courtflex.test/bookings/1', 'See booking', 'abc', 'https://api.courtflex.test/unsub');

        $html = $mail->render();
        $text = view($mail->content()->text, $mail->buildViewData() + ['message' => null])->render();

        expect($html)->toContain('Privacy policy')->toContain('Terms and conditions')->toContain((string) config('mail.from.address'))
            ->toContain("If the button doesn't work")->toContain('Stop emails like this')
            ->not->toContain('Night session')
            ->and($text)->toContain('See booking: https://courtflex.test/bookings/1')->toContain('Stop these emails: https://api.courtflex.test/unsub')
            ->and($mail->headers()->text)->toMatchArray([
                'List-Unsubscribe' => '<https://api.courtflex.test/unsub>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ]);
    });
});

describe('notices by email', function (): void {
    test('a notice is emailed when its category has email on, once, and not when it is off', function (): void {
        // Bookings email is on by default; open play and clubs is off.
        NotificationService::notifyOnce('k1', $this->player->id, 'bookings', 'booking_cancelled', 'Booking cancelled', 'Court 2 was cancelled.', '/bookings/1');
        NotificationService::notifyOnce('k1', $this->player->id, 'bookings', 'booking_cancelled', 'Booking cancelled', 'Court 2 was cancelled.', '/bookings/1');
        NotificationService::notify($this->player->id, 'clubs', 'club_news', 'Club news', 'New schedule.', '/clubs');

        expect(mailsTo($this->player, 'Booking cancelled'))->toBe(1)
            ->and(mailsTo($this->player, 'Club news'))->toBe(0);
    });

    test('email can be on while the app notice is off', function (): void {
        NotificationPreference::query()->create(['user_id' => $this->player->id, 'category' => 'matches', 'in_app' => false, 'email' => true]);

        expect(NotificationService::notify($this->player->id, 'matches', 'result_official', 'Result is official', '11-7.', '/matches/1'))->toBeNull()
            ->and(mailsTo($this->player, 'Result is official'))->toBe(1);
    });

    test('unconfirmed and suspended accounts get no notice emails', function (): void {
        $unverified = emailPlayer('Una Verified');
        $unverified->forceFill(['email_verified_at' => null])->save();
        $suspended = emailPlayer('Sus Pended');
        $suspended->forceFill(['account_status' => 'suspended'])->save();

        foreach ([$unverified, $suspended] as $user) {
            NotificationService::notify($user->id, 'bookings', 'booking_cancelled', 'Booking cancelled', 'x', '/bookings/1');
            expect(mailsTo($user, 'Booking cancelled'))->toBe(0);
        }
    });

    test('the signed link turns that email off, works without signing in, and refuses a changed link', function (): void {
        $url = MailNotifier::unsubscribeUrl($this->player, 'bookings');

        $this->get($url.'x')->assertForbidden();
        $this->get($url)->assertOk()->assertSee('Emails stopped');
        expect(NotificationService::preferences($this->player->id)['bookings'])->toBe(['in_app' => true, 'email' => false]);

        $this->post(MailNotifier::unsubscribeUrl($this->player, 'matches'))->assertOk();
        expect(NotificationService::preferences($this->player->id)['matches']['email'])->toBeFalse();

        NotificationService::notify($this->player->id, 'bookings', 'booking_cancelled', 'Booking cancelled', 'x', '/bookings/1');
        expect(mailsTo($this->player, 'Booking cancelled'))->toBe(0);
    });

    test('the link still works behind the HTTPS proxy, and cannot be pointed at someone else', function (): void {
        $other = emailPlayer('Other Player');
        $path = parse_url(MailNotifier::unsubscribeUrl($this->player, 'bookings'), PHP_URL_PATH);
        $query = parse_url(MailNotifier::unsubscribeUrl($this->player, 'bookings'), PHP_URL_QUERY);

        // nginx passes the request on as plain http to an internal host.
        $this->get('http://backend.internal'.$path.'?'.$query)->assertOk();
        $this->get(str_replace('/'.$this->player->id.'/', '/'.$other->id.'/', $path).'?'.$query)->assertForbidden();
        expect(NotificationService::preferences($other->id)['bookings']['email'])->toBeTrue();
    });
});

describe('account emails', function (): void {
    test('a new player is welcomed once their email is confirmed', function (): void {
        $user = User::factory()->unverified()->create(['name' => 'Nina New', 'account_status' => 'active']);
        PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => 'Nina New', 'visibility' => 'public']);
        expect(mailsTo($user, 'Welcome to CourtFlex'))->toBe(0);

        $user->forceFill(['email_verified_at' => now()])->save();
        $user->forceFill(['email_verified_at' => null])->save();
        $user->forceFill(['email_verified_at' => now()])->save();

        expect(mailsTo($user, 'Welcome to CourtFlex'))->toBe(1)
            // A player whose email was already confirmed is welcomed as their profile is made.
            ->and(mailsTo(emailPlayer('Ready Player'), 'Welcome to CourtFlex'))->toBe(1);
    });

    test('changing a password sends a security email', function (): void {
        $this->player->update(['password' => 'NewPassword123']);

        expect(mailsTo($this->player, 'Your CourtFlex password was changed'))->toBe(1);
    });

    test('a suspended person is told why, and told again when it is lifted', function (): void {
        $admin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();
        $url = "/api/v1/admin/users/{$this->player->id}/status";

        $this->actingAs($admin)->patchJson($url, ['status' => 'suspended', 'reason' => 'Repeated no-shows at Riverside'])->assertOk();
        $this->patchJson($url, ['status' => 'active'])->assertOk();

        expect(mailsTo($this->player, 'Your CourtFlex account is suspended'))->toBe(1)
            ->and(Mail::sent(CourtFlexMail::class, fn ($mail) => in_array('Reason: Repeated no-shows at Riverside', $mail->lines, true))->count())->toBe(1)
            ->and(mailsTo($this->player, 'Your CourtFlex account is active again'))->toBe(1);
    });

    test('feedback is acknowledged and its resolution is emailed', function (): void {
        $admin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();

        $id = $this->actingAs($this->player)->postJson('/api/v1/feedback', [
            'category' => 'bug', 'subject' => 'Map is blank', 'message' => 'The map on Courts shows nothing.',
        ])->assertCreated()->json('data.id');
        $this->actingAs($admin)->patchJson("/api/v1/admin/feedback/{$id}", ['status' => 'resolved'])->assertOk();

        expect(mailsTo($this->player, 'We received your feedback'))->toBe(1)
            ->and(mailsTo($this->player, 'Your feedback was resolved'))->toBe(1)
            ->and(Feedback::query()->count())->toBe(1);
    });
});

describe('subscription emails', function (): void {
    beforeEach(function (): void {
        $this->venue = Tenant::factory()->create(['name' => 'Riverside Courts', 'slug' => 'riverside', 'status' => 'active']);
        $this->owner = emailOwner($this->venue);
        $this->plan = SubscriptionPlan::query()->firstOrCreate(['slug' => 'starter'], [
            'name' => 'Starter', 'price' => 999, 'billing_interval' => 'monthly', 'is_active' => true,
        ]);
        $this->subscription = TenantSubscription::query()->create([
            'tenant_id' => $this->venue->id, 'subscription_plan_id' => $this->plan->id, 'billing_interval' => 'month',
            'status' => 'trialing', 'starts_at' => now()->subDays(10), 'trial_ends_at' => now()->addDays(2), 'current_period_end' => now()->addDays(2),
        ]);
    });

    test('owners hear about invoices, payments, plan changes and extended trials', function (): void {
        $invoice = SubscriptionInvoice::query()->create([
            'tenant_id' => $this->venue->id, 'tenant_subscription_id' => $this->subscription->id, 'invoice_number' => 'INV-9',
            'amount' => 999, 'status' => 'pending', 'due_at' => now()->addDays(2),
        ]);
        $invoice->update(['status' => 'paid', 'paid_at' => now(), 'payment_reference' => 'GC-77']);
        $this->subscription->update(['trial_ends_at' => now()->addDays(20)]);
        $other = SubscriptionPlan::query()->create(['name' => 'Pro', 'slug' => 'pro-x', 'price' => 2499, 'billing_interval' => 'monthly', 'is_active' => true]);
        $this->subscription->update(['subscription_plan_id' => $other->id]);

        expect(mailsTo($this->owner, 'Your Riverside Courts renewal invoice is ready'))->toBe(1)
            ->and(mailsTo($this->owner, 'Payment received for Riverside Courts'))->toBe(1)
            ->and(mailsTo($this->owner, 'Your Riverside Courts trial was extended'))->toBe(1)
            ->and(mailsTo($this->owner, 'Riverside Courts is now on the Pro plan'))->toBe(1)
            // The app notice that goes along with it isn't emailed a second time.
            ->and(Mail::sent(CourtFlexMail::class, fn ($mail) => $mail->hasTo($this->owner->email))->count())->toBe(4);
    });

    test('an expired plan is emailed when the nightly job expires it', function (): void {
        $this->subscription->update(['status' => 'cancelled', 'current_period_end' => now()->subDay()]);

        $this->artisan('subscriptions:process-expiration')->assertSuccessful();
        $this->artisan('subscriptions:process-expiration')->assertSuccessful();

        expect($this->subscription->fresh()->status)->toBe('expired')
            ->and(mailsTo($this->owner, 'Your Riverside Courts subscription has expired'))->toBe(1);
    });
});

describe('reminders', function (): void {
    test('bookings, open play and trials get one reminder however often the job runs', function (): void {
        $court = Court::factory()->create();
        Booking::factory()->confirmed()->create([
            'user_id' => $this->player->id, 'court_id' => $court->id, 'tenant_id' => $court->tenant_id,
            'starts_at' => now()->addHours(20), 'ends_at' => now()->addHours(21),
        ]);
        Booking::factory()->confirmed()->create([
            'user_id' => $this->player->id, 'court_id' => $court->id, 'tenant_id' => $court->tenant_id,
            'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
        ]);
        $venue = Tenant::factory()->create(['name' => 'Trial Courts', 'status' => 'active']);
        $owner = emailOwner($venue);
        $plan = SubscriptionPlan::query()->firstOrCreate(['slug' => 'starter'], ['name' => 'Starter', 'price' => 999, 'billing_interval' => 'monthly', 'is_active' => true]);
        TenantSubscription::query()->create([
            'tenant_id' => $venue->id, 'subscription_plan_id' => $plan->id, 'billing_interval' => 'month',
            'status' => 'trialing', 'starts_at' => now()->subDays(10), 'trial_ends_at' => now()->addDays(2),
        ]);

        $this->artisan('notifications:send-reminders')->assertSuccessful();
        $this->artisan('notifications:send-reminders')->assertSuccessful();

        expect(mailsTo($this->player, 'Your court booking is coming up'))->toBe(1)
            ->and(Mail::sent(CourtFlexMail::class, fn ($mail) => str_starts_with($mail->subjectLine, 'Your Trial Courts trial ends'))->count())->toBe(1)
            ->and($owner->fresh())->not->toBeNull();
    });
});
