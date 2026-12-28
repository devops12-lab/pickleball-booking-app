<?php

namespace App\Console\Commands;

use App\Models\TenantSubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ProcessExpiredSubscriptionsCommand extends Command
{
    protected $signature = 'subscriptions:process-expiration';

    protected $description = 'Move past_due subscriptions to expired after grace period (7 days)';

    public function handle(): int
    {
        try {
            // One at a time, so each owner hears that their plan expired.
            $expire = function ($query): int {
                $count = 0;
                $query->each(function (TenantSubscription $subscription) use (&$count): void {
                    $subscription->update(['status' => 'expired']);
                    $count++;
                });

                return $count;
            };

            $expired = $expire(TenantSubscription::where('status', 'past_due')
                ->whereNotNull('current_period_end')
                ->where('current_period_end', '<=', now()->subDays(7)));

            $cancelledExpired = $expire(TenantSubscription::where('status', 'cancelled')
                ->whereNotNull('current_period_end')
                ->where('current_period_end', '<=', now()));

            $total = $expired + $cancelledExpired;
            $this->info("Expired {$total} subscription(s) ({$expired} past_due, {$cancelledExpired} cancelled).");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('Subscription expiration processing failed', ['error' => $e->getMessage()]);
            $this->error('Failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
