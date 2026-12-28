<?php

namespace App\Services\Mail;

use App\Models\Feedback;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserSuspension;
use App\Support\Compat\Contract;
use App\Support\Compat\NotificationService;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Emails about the account itself: welcome, security, suspension, a venue's
 * subscription and replies to feedback. These are sent whatever the
 * notification settings say, because they concern the account.
 */
class AccountEmails
{
    public function __construct(private MailNotifier $mail) {}

    public function welcome(User $user): void
    {
        $this->mail->sendOnce(
            "welcome:{$user->id}",
            $user,
            'Welcome to CourtFlex',
            [
                'Hi '.self::firstName($user).', your CourtFlex account is ready.',
                'Find a court and book it in a few taps, join open play near you, enter tournaments and follow your ranking as you play.',
                'You choose which updates reach you by email in your notification settings.',
            ],
            '/home',
            'Open CourtFlex',
        );
    }

    public function passwordChanged(User $user): void
    {
        $this->mail->sendOnce(
            'password-changed:'.$user->id.':'.now()->format('YmdHis'),
            $user,
            'Your CourtFlex password was changed',
            [
                'The password for '.$user->email.' was changed on '.self::when(now()).' (Manila time).',
                "If this was you, there's nothing else to do.",
                "If it wasn't, reset your password straight away and write to us at ".config('mail.from.address').'.',
            ],
            '/forgot-password',
            'Reset my password',
            isAccountNotice: true,
        );
    }

    public function suspended(UserSuspension $suspension): void
    {
        $user = $suspension->user;

        if ($user === null) {
            return;
        }

        $this->mail->sendOnce(
            "suspended:{$suspension->id}",
            $user,
            'Your CourtFlex account is suspended',
            [
                'Hi '.self::firstName($user).', a CourtFlex administrator suspended your account, so you can\'t sign in for now.',
                'Reason: '.$suspension->reason,
                'Your bookings, payments and history are kept. If you think this is a mistake, reply to this email or write to '.config('mail.from.address').'.',
            ],
            isAccountNotice: true,
        );
    }

    public function reactivated(UserSuspension $suspension): void
    {
        $user = $suspension->user;

        if ($user === null) {
            return;
        }

        $this->mail->sendOnce(
            "reactivated:{$suspension->id}",
            $user,
            'Your CourtFlex account is active again',
            ['Hi '.self::firstName($user).', your account was reactivated. You can sign in again.'],
            '/login',
            'Sign in',
            isAccountNotice: true,
        );
    }

    public function renewalInvoice(SubscriptionInvoice $invoice): void
    {
        $venue = $invoice->tenant;

        if ($venue === null) {
            return;
        }

        $this->toOwners(
            $venue,
            "invoice:{$invoice->id}",
            "Your {$venue->name} renewal invoice is ready",
            [
                "Invoice {$invoice->invoice_number} for ₱".Contract::money($invoice->amount).' is ready.',
                $invoice->due_at === null ? 'Pay it to keep your plan running.' : 'Pay it by '.self::when($invoice->due_at, false).' to keep your plan running without a break.',
                'CourtFlex never charges you automatically. Pay with one of the listed payment channels and upload the receipt.',
            ],
            'Pay the invoice',
        );
    }

    public function paymentReceived(SubscriptionInvoice $invoice): void
    {
        $venue = $invoice->tenant;
        $subscription = $invoice->subscription;

        if ($venue === null) {
            return;
        }

        $until = $subscription?->current_period_end ?? $subscription?->ends_at;
        $this->toOwners(
            $venue,
            "invoice-paid:{$invoice->id}",
            "Payment received for {$venue->name}",
            [
                'We received ₱'.Contract::money($invoice->amount)." for invoice {$invoice->invoice_number}.",
                $until === null ? 'Your plan is active.' : 'Your '.($subscription?->plan?->name ?? '').' plan is active until '.self::when($until, false).'.',
                $invoice->payment_reference === null ? '' : 'Reference: '.$invoice->payment_reference,
            ],
            'See your subscription',
        );
    }

    public function planChanged(TenantSubscription $subscription): void
    {
        $venue = $subscription->tenant;

        if ($venue === null) {
            return;
        }

        $this->toOwners(
            $venue,
            'plan:'.$subscription->id.':'.$subscription->subscription_plan_id.':'.now()->format('YmdHi'),
            "{$venue->name} is now on the ".($subscription->plan?->name ?? 'new').' plan',
            [
                'Your venue moved to the '.($subscription->plan?->name ?? 'new').' plan.',
                'See what it includes, and any invoice for it, on your subscription page.',
            ],
            'See your subscription',
        );
    }

    public function trialExtended(TenantSubscription $subscription): void
    {
        $venue = $subscription->tenant;

        if ($venue === null || $subscription->trial_ends_at === null) {
            return;
        }

        $this->toOwners(
            $venue,
            'trial-extended:'.$subscription->id.':'.$subscription->trial_ends_at->format('Ymd'),
            "Your {$venue->name} trial was extended",
            ['Your free trial now runs until '.self::when($subscription->trial_ends_at, false).'.'],
            'See your subscription',
        );
    }

    public function trialEnding(TenantSubscription $subscription): void
    {
        $venue = $subscription->tenant;

        if ($venue === null || $subscription->trial_ends_at === null) {
            return;
        }

        $this->toOwners(
            $venue,
            'trial-ending:'.$subscription->id.':'.$subscription->trial_ends_at->format('Ymd'),
            "Your {$venue->name} trial ends ".self::when($subscription->trial_ends_at, false),
            [
                'Your free trial ends on '.self::when($subscription->trial_ends_at, false).'.',
                'Choose a plan before then to keep taking bookings without a break.',
            ],
            'Choose a plan',
        );
    }

    public function expired(TenantSubscription $subscription): void
    {
        $venue = $subscription->tenant;

        if ($venue === null) {
            return;
        }

        $this->toOwners(
            $venue,
            'expired:'.$subscription->id.':'.($subscription->current_period_end?->format('Ymd') ?? 'none'),
            "Your {$venue->name} subscription has expired",
            [
                'Your plan ended, so some venue features are paused.',
                'Renew from your subscription page to turn them back on. Your courts, bookings and records are kept.',
            ],
            'Renew now',
        );
    }

    public function feedbackReceived(Feedback $feedback): void
    {
        if ($feedback->user === null) {
            return;
        }

        $this->mail->sendOnce(
            "feedback-received:{$feedback->id}",
            $feedback->user,
            'We received your feedback',
            [
                'Thanks for telling us about "'.Str::limit($feedback->subject, 80).'".',
                'The CourtFlex team reads every message. You can follow its status on the Feedback page.',
            ],
            '/feedback',
            'See your feedback',
        );
    }

    public function feedbackResolved(Feedback $feedback): void
    {
        if ($feedback->user === null) {
            return;
        }

        $this->mail->sendOnce(
            "feedback-resolved:{$feedback->id}",
            $feedback->user,
            'Your feedback was resolved',
            [
                'We resolved "'.Str::limit($feedback->subject, 80).'".',
                'Thank you for helping us make CourtFlex better.',
            ],
            '/feedback',
            'See your feedback',
        );
    }

    /**
     * Each owner of a venue, with the same subscription email. A notice in
     * the app goes along with it.
     *
     * @param  list<string>  $lines
     */
    private function toOwners(Tenant $venue, string $key, string $subject, array $lines, string $label): void
    {
        $path = "/owner/v/{$venue->slug}/subscription";
        $lines = array_values(array_filter($lines, fn (string $line): bool => $line !== ''));

        foreach (self::owners($venue) as $owner) {
            NotificationService::notifyOnce($key, (int) $owner->id, 'platform', 'subscription', $subject, $lines[0], $path);
            $this->mail->sendOnce("{$key}:{$owner->id}", $owner, $subject, $lines, $path, $label);
        }
    }

    /**
     * @return Collection<int, User>
     */
    private static function owners(Tenant $venue): Collection
    {
        return TenantUser::query()
            ->with('user')
            ->where('tenant_id', $venue->id)
            ->where('status', 'active')
            ->whereHas('role', fn ($q) => $q->where('name', 'owner'))
            ->get()
            ->map(fn (TenantUser $row): ?User => $row->user)
            ->filter()
            ->values();
    }

    private static function firstName(User $user): string
    {
        $first = preg_split('/\s+/', trim((string) $user->name))[0] ?? '';

        return $first !== '' ? $first : 'there';
    }

    private static function when(CarbonInterface $at, bool $withTime = true): string
    {
        return $at->copy()->setTimezone('Asia/Manila')->format($withTime ? 'F j, Y g:i A' : 'F j, Y');
    }
}
