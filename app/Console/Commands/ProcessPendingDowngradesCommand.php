<?php

namespace App\Console\Commands;

use App\Models\TenantSubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessPendingDowngradesCommand extends Command
{
    protected $signature = 'subscriptions:process-downgrades';

    protected $description = 'Apply pending plan downgrades and billing interval changes at period end';

    public function handle(): int
    {
        try {
            $subscriptions = TenantSubscription::with('plan')
                ->whereIn('status', ['active', 'cancelled'])
                ->whereNotNull('current_period_end')
                ->where('current_period_end', '<=', now())
                ->where(function ($q): void {
                    $q->whereNotNull('pending_plan_id')
                        ->orWhereNotNull('pending_billing_interval');
                })
                ->get();

            $processed = 0;

            foreach ($subscriptions as $subscription) {
                try {
                    DB::transaction(function () use ($subscription): void {
                        $updates = [];

                        if ($subscription->pending_plan_id) {
                            $updates['subscription_plan_id'] = $subscription->pending_plan_id;
                            $updates['plan_snapshot'] = null;
                            $updates['pending_plan_id'] = null;

                            $subscription->tenant?->update(['subscription_plan_id' => $subscription->pending_plan_id]);
                        }

                        if ($subscription->pending_billing_interval) {
                            $updates['billing_interval'] = $subscription->pending_billing_interval;
                            $updates['pending_billing_interval'] = null;
                        }

                        if (! empty($updates)) {
                            $subscription->update($updates);
                        }
                    });

                    $processed++;
                } catch (\Throwable $e) {
                    Log::error('Failed to process downgrade for subscription', [
                        'subscription_id' => $subscription->id,
                        'tenant_id' => $subscription->tenant_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $this->info("Processed {$processed} pending change(s).");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('Pending downgrade processing failed', ['error' => $e->getMessage()]);
            $this->error('Failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
