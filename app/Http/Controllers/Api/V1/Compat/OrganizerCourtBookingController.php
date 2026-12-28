<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Booking;
use App\Models\EventCourtBooking;
use App\Services\OrganizerCourtBookings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /organizer/court-bookings` — the organizer's own upcoming court bookings,
 * whether each can be used to host, and the events already played on it.
 */
class OrganizerCourtBookingController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly OrganizerCourtBookings $bookings) {}

    public function index(Request $request): JsonResponse
    {
        $bookings = $this->bookings->upcoming((int) $request->user()->id);
        $links = EventCourtBooking::query()
            ->whereIn('booking_id', $bookings->pluck('id'))
            ->whereNull('ended_at')
            ->get()
            ->groupBy('booking_id');

        return $this->successResponse(data: $bookings->map(function (Booking $booking) use ($links): array {
            $problem = $this->bookings->problem($booking);

            return [
                'id' => (string) $booking->id,
                'booking_code' => (string) $booking->booking_reference,
                'venue' => ['id' => (string) $booking->tenant_id, 'name' => (string) $booking->tenant?->name],
                'court' => ['id' => (string) $booking->court_id, 'name' => (string) $booking->court?->name],
                'starts_at' => $booking->starts_at->toIso8601String(),
                'ends_at' => $booking->ends_at->toIso8601String(),
                'timezone' => (string) ($booking->tenant?->venueProfile?->timezone ?: 'Asia/Manila'),
                'usable' => $problem === null,
                'problem' => $problem,
                'events' => ($links->get($booking->id) ?? collect())
                    ->map(function (EventCourtBooking $link): ?array {
                        $event = $link->event();

                        return $event === null || in_array($event->getRawOriginal('status'), ['cancelled', 'rejected'], true) ? null : [
                            'type' => $link->event_type,
                            'id' => (string) $link->event_id,
                            'name' => (string) ($event->title ?? $event->name),
                            'starts_at' => $event->starts_at->toIso8601String(),
                            'ends_at' => $event->ends_at->toIso8601String(),
                        ];
                    })
                    ->filter()
                    ->values()
                    ->all(),
            ];
        })->values()->all());
    }
}
