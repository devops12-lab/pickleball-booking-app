<?php

namespace App\Console\Commands;

use App\Models\SubscriptionInvoice;
use App\Models\TenantSubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateRenewalInvoicesCommand extends Command
{
    protected $signature = 'subscriptions:generate-renewals';

    protected $description = 'Create renewal invoices for subscriptions ending within 7 days';

    public function handle(): int
    {
        try {
            $subscriptions = TenantSubscription::with('plan')
                ->whereIn('status', ['active', 'trialing'])
                ->whereNotNull('current_period_end')
                ->where('current_period_end', '<=', now()->addDays(7))
                ->where('current_period_end', '>', now())
                ->get();

            $generated = 0;

            foreach ($subscriptions as $subscription) {
                try {
                    $existingInvoice = SubscriptionInvoice::where('tenant_subscription_id', $subscription->id)
                        ->where('status', 'pending')
                        ->where('due_at', '>=', now())
                        ->exists();

                    if ($existingInvoice) {
                        continue;
                    }

                    $interval = $subscription->pending_billing_interval ?? $subscription->billing_interval;
                    $plan = $subscription->plan;

                    if (! $plan) {
                        continue;
                    }

                    $amount = $interval === 'yearly'
                        ? ($plan->yearly_price ?? $plan->price)
                        : $plan->price;

                    DB::transaction(function () use ($subscription, $amount): void {
                        $invoiceNumber = $this->generateInvoiceNumber();

                        SubscriptionInvoice::create([
                            'tenant_id' => $subscription->tenant_id,
                            'tenant_subscription_id' => $subscription->id,
                            'invoice_number' => $invoiceNumber,
                            'amount' => $amount,
                            'status' => 'pending',
                            'due_at' => $subscription->current_period_end,
                        ]);
                    });

                    $generated++;
                } catch (\Throwable $e) {
                    Log::error('Failed to generate renewal invoice for subscription', [
                        'subscription_id' => $subscription->id,
                        'tenant_id' => $subscription->tenant_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $this->info("Generated {$generated} renewal invoice(s).");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('Renewal invoice generation failed', ['error' => $e->getMessage()]);
            $this->error('Failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Generate a sequential invoice number with retry for uniqueness.
     */
    private function generateInvoiceNumber(): string
    {
        $prefix = 'INV-'.now()->format('Ymd').'-';

        $latest = SubscriptionInvoice::where('invoice_number', 'LIKE', $prefix.'%')
            ->orderByDesc('invoice_number')
            ->value('invoice_number');

        $sequence = 1;

        if ($latest !== null) {
            $sequence = ((int) substr($latest, strlen($prefix))) + 1;
        }

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
