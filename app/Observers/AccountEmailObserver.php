<?php

namespace App\Observers;

use App\Models\PlayerProfile;
use App\Models\SubscriptionInvoice;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Models\UserSuspension;
use App\Services\Mail\AccountEmails;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the account emails when the records behind them change, whichever
 * screen or scheduled job changed them. Watches users, player profiles,
 * suspensions, subscriptions and subscription invoices.
 */
class AccountEmailObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private AccountEmails $emails) {}

    public function created(Model $model): void
    {
        $this->safely(function () use ($model): void {
            match (true) {
                $model instanceof UserSuspension => $this->emails->suspended($model),
                $model instanceof SubscriptionInvoice => in_array($model->status, ['pending', 'issued'], true) ? $this->emails->renewalInvoice($model) : null,
                // A new player whose email is already confirmed.
                $model instanceof PlayerProfile => ($user = User::query()->find($model->user_id)) !== null && $user->email_verified_at !== null
                    ? $this->emails->welcome($user)
                    : null,
                default => null,
            };
        });
    }

    public function updated(Model $model): void
    {
        $this->safely(function () use ($model): void {
            if ($model instanceof User) {
                if ($model->wasChanged('password')) {
                    $this->emails->passwordChanged($model);
                }

                // A player who just confirmed their email.
                if ($model->wasChanged('email_verified_at') && $model->getOriginal('email_verified_at') === null && $model->email_verified_at !== null
                    && PlayerProfile::query()->where('user_id', $model->id)->exists()) {
                    $this->emails->welcome($model);
                }

                return;
            }

            if ($model instanceof UserSuspension && $model->wasChanged('lifted_at') && $model->lifted_at !== null) {
                $this->emails->reactivated($model);

                return;
            }

            if ($model instanceof SubscriptionInvoice && $model->wasChanged('status') && $model->status === 'paid') {
                $this->emails->paymentReceived($model);

                return;
            }

            if ($model instanceof TenantSubscription) {
                if ($model->wasChanged('subscription_plan_id')) {
                    $this->emails->planChanged($model);
                }

                $trialWas = $model->getOriginal('trial_ends_at');
                if ($model->wasChanged('trial_ends_at') && $model->trial_ends_at !== null && $trialWas !== null && $model->trial_ends_at->greaterThan($trialWas)) {
                    $this->emails->trialExtended($model);
                }

                if ($model->wasChanged('status') && $model->status === 'expired') {
                    $this->emails->expired($model);
                }
            }
        });
    }

    /** An email problem never stops the change that caused it. */
    private function safely(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $error) {
            Log::warning('Account email not queued', ['error' => $error->getMessage()]);
        }
    }
}
