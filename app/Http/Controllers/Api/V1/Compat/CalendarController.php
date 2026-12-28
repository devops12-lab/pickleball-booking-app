<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesClub;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlockedSchedule;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Services\BookingHoldService;
use App\Support\Compat\Contract;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /api/v1/clubs/{club}/calendar?date=YYYY-MM-DD — one day of court
 * occupancy: open hours, the courts, every block, and the closures.
 */
class CalendarController extends Controller
{
    use ApiResponse, AuthorizesClub;

    public function __construct(private readonly BookingHoldService $holds) {}

    public function show(Request $request, Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessMember($club)) {
            return $denied;
        }

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $timezone = $club->venueProfile?->timezone ?: 'Asia/Manila';
        $day = CarbonImmutable::parse($validated['date'].' 00:00:00', $timezone);
        $dayEnd = $day->endOfDay();

        $this->holds->cancelExpired();

        $courts = $club->courts()->orderBy('id')->with(['operatingHours', 'priceRules'])->get();

        $bookings = Booking::query()
            ->where('tenant_id', $club->id)
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->where('starts_at', '<', $dayEnd->utc())
            ->where('ends_at', '>', $day->utc())
            ->with(['user', 'creator', 'payments', 'receipts.reviewer'])
            ->orderBy('starts_at')
            ->get();

        $closures = CourtBlockedSchedule::query()
            ->where('tenant_id', $club->id)
            ->where('starts_at', '<', $dayEnd->utc())
            ->where('ends_at', '>', $day->utc())
            ->get();

        [$opensAt, $closesAt] = $this->openingWindow($courts, $day);

        $blocks = $bookings->map(fn (Booking $booking): array => [
            'reservation_id' => (string) $booking->id,
            'court_id' => (string) $booking->court_id,
            'reservation_type' => 'booking',
            'starts_at' => $booking->starts_at->toIso8601String(),
            'ends_at' => $booking->ends_at->toIso8601String(),
            'status' => match ($booking->status) {
                'confirmed' => 'confirmed',
                'completed' => 'completed',
                default => 'held',
            },
            'label' => (string) $booking->booking_reference,
            'booking' => Contract::booking($booking),
        ])->concat($this->eventBlocks($club, $day, $dayEnd))->values()->all();

        return $this->successResponse(data: [
            'date' => $validated['date'],
            'opens_at' => $opensAt->toIso8601String(),
            'closes_at' => $closesAt->toIso8601String(),
            'courts' => $courts->map(fn (Court $court) => Contract::court($court))->all(),
            'blocks' => $blocks,
            'closures' => $closures->map(fn (CourtBlockedSchedule $closure): array => [
                'court_id' => (string) $closure->court_id,
                'starts_at' => $closure->starts_at->toIso8601String(),
                'ends_at' => $closure->ends_at->toIso8601String(),
                'reason' => (string) ($closure->reason ?? ''),
            ])->values()->all(),
        ]);
    }

    /**
     * Sessions and the venue's own tournaments take courts too, so the front
     * desk sees why a time can't be booked.
     *
     * @return list<array<string, mixed>>
     */
    private function eventBlocks(Tenant $club, CarbonImmutable $day, CarbonImmutable $dayEnd): array
    {
        $blocks = [];

        $sessions = OpenPlaySession::query()
            ->where('tenant_id', $club->id)
            ->whereNotIn('status', ['draft', 'cancelled', 'rejected'])
            ->where('starts_at', '<', $dayEnd->utc())
            ->where('ends_at', '>', $day->utc())
            ->with('courts')
            ->orderBy('starts_at')
            ->get();

        foreach ($sessions as $session) {
            $status = match (true) {
                $session->getRawOriginal('status') === 'pending_approval' => 'held',
                $session->status->isTerminal() || $session->ends_at->isPast() => 'completed',
                default => 'confirmed',
            };

            foreach ($session->courts->modelKeys() ?: array_filter([$session->court_id]) as $courtId) {
                $blocks[] = [
                    'reservation_id' => "session-{$session->id}-{$courtId}",
                    'court_id' => (string) $courtId,
                    'reservation_type' => 'open_play',
                    'starts_at' => $session->starts_at->toIso8601String(),
                    'ends_at' => $session->ends_at->toIso8601String(),
                    'status' => $status,
                    'label' => (string) $session->title,
                    'booking' => null,
                ];
            }
        }

        $tournaments = Tournament::query()
            ->where('tenant_id', $club->id)
            ->where(fn ($query) => $query->whereNull('host_type')->orWhere('host_type', 'venue'))
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '<', $dayEnd->utc())
            ->where('ends_at', '>', $day->utc())
            ->orderBy('starts_at')
            ->get();

        foreach ($tournaments as $tournament) {
            foreach ($tournament->court_ids ?? [] as $courtId) {
                $blocks[] = [
                    'reservation_id' => "tournament-{$tournament->id}-{$courtId}",
                    'court_id' => (string) $courtId,
                    'reservation_type' => 'private_event',
                    'starts_at' => $tournament->starts_at->toIso8601String(),
                    'ends_at' => $tournament->ends_at->toIso8601String(),
                    'status' => $tournament->status === 'completed' ? 'completed' : 'confirmed',
                    'label' => (string) $tournament->name,
                    'booking' => null,
                ];
            }
        }

        return $blocks;
    }

    /**
     * Earliest opening and latest closing across the club's courts for that
     * weekday, defaulting to 06:00-22:00 when no court has hours stored.
     *
     * @param  Collection<int, Court>  $courts
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function openingWindow($courts, CarbonImmutable $day): array
    {
        $spans = [];

        foreach ($courts as $court) {
            $hours = collect(Contract::hours($court))->firstWhere('weekday', $day->dayOfWeek);

            if (! $hours || $hours['is_closed'] || ! $hours['opens_at'] || ! $hours['closes_at']) {
                continue;
            }

            $spans[] = ['opens_at' => $hours['opens_at'], 'closes_at' => $hours['closes_at']];
        }

        if ($spans === []) {
            return Contract::hoursWindow($day->format('Y-m-d'), '06:00', '22:00', $day->timezone);
        }

        // An overnight court closes on the next date, so the latest close is the
        // one furthest from the start of the day, not the largest clock string.
        return Contract::widestWindow($day->format('Y-m-d'), $spans, $day->timezone);
    }
}
