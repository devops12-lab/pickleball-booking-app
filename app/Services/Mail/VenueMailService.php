<?php

namespace App\Services\Mail;

use App\Models\Tenant;

/**
 * The email a venue's owner gets when the Super Admin approves the venue: the
 * review is over and the dashboard is theirs to set up. Re-approving a venue
 * that had been declined sends it again, which is what the owner needs.
 */
class VenueMailService
{
    public function __construct(private readonly EmailSettingsService $mail) {}

    public function sendVenueApproved(Tenant $tenant): bool
    {
        $tenant->loadMissing(['venueProfile', 'tenantUsers.role', 'tenantUsers.user', 'subscription']);

        $owner = $tenant->tenantUsers
            ->first(fn ($row): bool => $row->status === 'active' && $row->role?->name === 'owner')
            ?->user;

        $email = trim((string) ($owner?->email ?: $tenant->business_email));

        // No address to write to: the approval itself still stands.
        if ($email === '') {
            return false;
        }

        $name = trim((string) $owner?->name);
        $firstName = $name !== '' ? explode(' ', $name)[0] : 'there';
        $venue = (string) $tenant->name;
        $timezone = $tenant->venueProfile?->timezone ?: 'Asia/Manila';
        $trialEnds = $tenant->subscription?->trial_ends_at;

        return $this->mail->trySend(
            $email,
            "{$venue} is approved — ready to set up",
            [
                "Hi {$firstName}, good news: CourtFlex approved {$venue}.",
                'Your owner dashboard is ready. Add your courts and opening hours, set your prices and booking rules, then share your page with players.',
                $trialEnds !== null
                    ? 'Your free trial runs to '.$trialEnds->copy()->setTimezone($timezone)->format('M j, Y').'.'
                    : 'Your free trial starts today.',
                'Sign in with this email address to get started.',
            ],
            $this->mail->frontendUrl('login?next='.rawurlencode('/owner/v/'.$tenant->slug)),
            'Set up my venue',
        );
    }
}
