<?php

namespace App\Observers;

use App\Models\Booking;
use App\Services\OrganizerCourtBookings;

/**
 * Keeps organizers' events in step with the court bookings they are played on,
 * whichever path changed the booking.
 */
class BookingObserver
{
    public function __construct(private readonly OrganizerCourtBookings $bookings) {}

    public function created(Booking $booking): void
    {
        $this->bookings->bookingChanged($booking);
    }

    public function updated(Booking $booking): void
    {
        if ($booking->wasChanged(['status', 'starts_at', 'ends_at', 'court_id', 'user_id'])) {
            $this->bookings->bookingChanged($booking);
        }
    }
}
