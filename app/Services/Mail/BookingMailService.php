<?php

namespace App\Services\Mail;

use App\Models\Booking;

/**
 * The email a player gets once their court booking is settled: confirmed *and*
 * paid. It is called at the two moments money completes a booking — a payment
 * recorded at the desk, or an e-wallet receipt approved — so a booking that is
 * only confirmed (pay at the court) does not send one.
 */
class BookingMailService
{
    public function __construct(private readonly EmailSettingsService $mail) {}

    /**
     * The email a player or guest gets the moment their court booking is made:
     * a confirmed booking (pay at the court) or one held for an e-wallet receipt.
     */
    public function sendBookingConfirmed(Booking $booking): bool
    {
        $booking->loadMissing(['tenant.venueProfile', 'court', 'user']);

        if (in_array($booking->status, ['cancelled', 'expired'], true)) {
            return false;
        }

        $email = trim((string) ($booking->user?->email ?: $booking->guest_email));

        if ($email === '') {
            return false;
        }

        $timezone = $booking->tenant?->venueProfile?->timezone ?: 'Asia/Manila';
        $starts = $booking->starts_at->copy()->setTimezone($timezone);
        $ends = $booking->ends_at->copy()->setTimezone($timezone);
        $club = $booking->tenant?->name ?? 'The venue';
        $court = $booking->court?->name ?? 'Your court';
        $name = trim((string) ($booking->user?->name ?: $booking->guest_name));
        $firstName = $name !== '' ? explode(' ', $name)[0] : 'there';
        $guest = $booking->user === null;
        $held = $booking->status === 'pending';

        return $this->mail->trySend(
            $email,
            $held
                ? "Booking {$booking->booking_reference} is held — send your payment receipt"
                : "Booking {$booking->booking_reference} at {$club} is confirmed",
            [
                $held
                    ? "Hi {$firstName}, {$club} is holding {$court} for you until your payment is in."
                    : "Hi {$firstName}, {$club} has your booking at {$court}.",
                'When: '.$starts->format('D, M j').' · '.$starts->format('g:i A').'–'.$ends->format('g:i A'),
                'Total: ₱'.number_format((float) $booking->total_amount, 2),
                $held
                    ? 'Send your e-wallet receipt from the booking page before the hold runs out, or the court is freed.'
                    : 'Pay at the front desk when you arrive.',
                "Booking code: {$booking->booking_reference}",
                'Keep this email — show the code at the front desk when you arrive.',
            ],
            $this->mail->frontendUrl($guest ? 'find-booking' : "bookings/{$booking->id}"),
            $guest ? 'Find my booking' : 'View booking',
        );
    }

    public function sendBookingPaid(Booking $booking): bool
    {
        $booking->refresh();

        if ($booking->status !== 'confirmed') {
            return false;
        }

        $paid = (float) $booking->payments()
            ->whereIn('status', ['verified', 'paid'])
            ->sum('amount');

        // A peso or two of rounding should not keep the email back.
        if ($paid + 0.005 < (float) $booking->total_amount) {
            return false;
        }

        $booking->loadMissing(['tenant.venueProfile', 'court', 'user']);

        $email = trim((string) ($booking->user?->email ?: $booking->guest_email));

        if ($email === '') {
            return false;
        }

        $timezone = $booking->tenant?->venueProfile?->timezone ?: 'Asia/Manila';
        $starts = $booking->starts_at->copy()->setTimezone($timezone);
        $ends = $booking->ends_at->copy()->setTimezone($timezone);
        $club = $booking->tenant?->name ?? 'The venue';
        $court = $booking->court?->name ?? 'your court';
        $name = trim((string) ($booking->user?->name ?: $booking->guest_name));
        $firstName = $name !== '' ? explode(' ', $name)[0] : 'there';
        $guest = $booking->user === null;

        return $this->mail->trySend(
            $email,
            "Booking {$booking->booking_reference} is confirmed and paid",
            [
                "Hi {$firstName}, {$club} confirmed your booking at {$court} and your payment is in.",
                'When: '.$starts->format('D, M j').' · '.$starts->format('g:i A').'–'.$ends->format('g:i A'),
                'Paid: ₱'.number_format($paid, 2),
                "Booking code: {$booking->booking_reference}",
                'Keep this email — show the code at the front desk when you arrive.',
            ],
            $this->mail->frontendUrl($guest ? 'find-booking' : "bookings/{$booking->id}"),
            $guest ? 'Find my booking' : 'View booking',
        );
    }
}
