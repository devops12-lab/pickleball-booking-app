<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\EventReceipts;
use App\Services\OpenPlay\Registrations;
use App\Services\OpenPlay\SessionFees;
use App\Services\OpenPlay\SkillGroups;
use App\Services\OrganizerCourtBookings;
use App\Support\Compat\Contract;
use App\Support\EventMoneyAccess;
use App\Support\EventVisibility;
use App\Support\OpenPlay\SessionPaymentsView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Requests, the waitlist, guests, substitutes and receipts of a session. */
class OpenPlayRegistrationController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly Registrations $registrations,
        private readonly SessionFees $fees,
        private readonly EventReceipts $receipts,
        private readonly OrganizerCourtBookings $courtBookings,
        private readonly AuditLogService $auditLog,
    ) {}

    // ─── The host ───────────────────────────────────────────────────────────────

    public function approve(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        Gate::authorize('manage', $session);

        return $this->change($request, $session, function () use ($request, $session, $participant): string {
            $row = $this->registrations->approve($session, $participant, $request->user());

            return $row->status === 'waitlisted' ? "Approved. The session is full, so they're number {$row->waitlist_position} on the waitlist." : 'Approved. They have a spot.';
        });
    }

    public function decline(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        Gate::authorize('manage', $session);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $reason = trim((string) ($data['reason'] ?? '')) ?: null;

        return $this->change($request, $session, function () use ($request, $session, $participant, $reason): string {
            $this->registrations->decline($session, $participant, $request->user(), $reason);

            return 'Request declined.';
        });
    }

    public function promote(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        Gate::authorize('manage', $session);

        return $this->change($request, $session, function () use ($request, $session, $participant): string {
            $this->registrations->promote($session, $participant, $request->user());

            return 'They have a spot now.';
        });
    }

    public function offer(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        Gate::authorize('manage', $session);

        return $this->change($request, $session, function () use ($request, $session, $participant): string {
            $this->registrations->offer($session, $participant, $request->user());

            return 'Spot offered. It stays held until they answer or the time runs out.';
        });
    }

    public function reorder(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        Gate::authorize('manage', $session);
        $data = $request->validate(['position' => ['required', 'integer', 'min:1', 'max:1000']]);

        return $this->change($request, $session, function () use ($request, $session, $participant, $data): string {
            $this->registrations->reorder($session, $participant, (int) $data['position'], $request->user());

            return 'Waitlist updated.';
        });
    }

    public function replace(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        Gate::authorize('manage', $session);
        $data = $request->validate([
            'player_id' => ['required_without:guest_name', 'nullable', 'integer'],
            ...$this->guestRules('guest_name', ['required_without:player_id', 'nullable']),
        ], $this->guestMessages('guest_name'));
        $user = isset($data['player_id']) ? User::query()->whereHas('playerProfile')->find((int) $data['player_id']) : null;

        if (isset($data['player_id']) && $user === null) {
            return $this->fieldError('player_id', 'Choose a player.');
        }

        return $this->change($request, $session, function () use ($request, $session, $participant, $user, $data): string {
            $this->registrations->replace($session, $participant, [
                'user' => $user,
                'is_member' => $user !== null && $this->isMember($session, (int) $user->id),
                'guest_name' => $data['guest_name'] ?? null,
                'level' => $data['level'] ?? null,
            ], $request->user());

            return 'Player replaced.';
        });
    }

    // ─── The player, and guests ─────────────────────────────────────────────────

    /** A player brings a guest when the host allows it. The host can always add one. */
    public function addGuest(Request $request, OpenPlaySession $session): JsonResponse
    {
        $user = $request->user();
        $isHost = Contract::canManageOpenPlay($session, (int) $user->id);
        $data = $request->validate([
            ...$this->guestRules('name', ['required']),
            'preferred_group_id' => ['nullable', 'integer'],
        ], $this->guestMessages('name'));
        $status = Contract::openPlayStatus($session);

        if (! in_array($status, ['published', 'live'], true) || $session->status->isTerminal()) {
            return $this->errorResponse('Guests can only be added to upcoming or live sessions.', code: Response::HTTP_CONFLICT);
        }

        if (! EventVisibility::canOpen($session, (int) $user->id)) {
            return $this->errorResponse('Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        if (! $isHost) {
            if (now()->greaterThan($session->registration_deadline ?? $session->starts_at)) {
                return $this->errorResponse('Registration for this session has closed.', code: Response::HTTP_CONFLICT);
            }

            if ($session->court_request_status === 'pending' || $this->courtBookings->isMissingCourts($session)) {
                return $this->errorResponse("The host is still arranging the courts, so this session can't take players right now.", code: Response::HTTP_CONFLICT);
            }
        }

        $group = isset($data['preferred_group_id']) ? (int) $data['preferred_group_id'] : null;
        $candidate = $this->registrations->candidate(null, $group)->fill(['guest_name' => $data['name'], 'event_level' => $data['level'] ?? null]);

        if (! $isHost && ($problem = $this->registrations->joinProblem($session, $candidate)) !== null) {
            return $this->fieldError($problem[0] === 'skill_level' ? 'level' : $problem[0], $problem[1]);
        }

        return $this->change($request, $session, function () use ($session, $user, $data, $group, $isHost): string {
            $row = $this->registrations->addGuest($session, $data['name'], $user, ['level' => $data['level'] ?? null, 'group_id' => $group, 'by_host' => $isHost]);
            $this->auditLog->log('open_play.registration.guest_added', $row, (int) $session->tenant_id, $user, null, ['guest_name' => $row->guest_name, 'status' => $row->status]);

            return match ($row->status) {
                'requested' => "{$row->guest_name} is waiting for the host's approval.",
                'waitlisted' => "{$row->guest_name} is number {$row->waitlist_position} on the waitlist.",
                default => "{$row->guest_name} has a spot.",
            };
        }, Response::HTTP_CREATED);
    }

    /** Take the spot that is held for the player or their guest. */
    public function accept(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        $this->authorizeOwn($request, $participant);

        return $this->change($request, $session, function () use ($request, $session, $participant): string {
            $this->registrations->accept($session, $participant, $request->user());

            return "You're in.";
        });
    }

    /** The player gives up a guest's spot, or an offer they don't want. */
    public function giveUp(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        $this->authorizeOwn($request, $participant);

        if (in_array($participant->status, ['checked_in', 'completed'], true)) {
            return $this->errorResponse('Already checked in. Ask the host to take them off the list.', code: Response::HTTP_CONFLICT);
        }

        $hours = (int) (Contract::settings($session->tenant?->venueProfile)['open_play_cancellation_hours'] ?? 12);

        if ($participant->status === 'registered' && now()->greaterThan($session->starts_at->copy()->subHours($hours))) {
            return $this->errorResponse("Cancellations closed {$hours} hours before the start. Message the host.", code: Response::HTTP_CONFLICT);
        }

        return $this->change($request, $session, function () use ($request, $session, $participant): string {
            $this->registrations->leave($session, $participant, $request->user());
            $this->auditLog->log('open_play.registration.withdrawn', $participant, (int) $session->tenant_id, $request->user());

            return $participant->isGuest() ? "{$participant->guest_name} is off the list." : "You've left this session.";
        });
    }

    // ─── Receipts and payments ──────────────────────────────────────────────────

    /** Send a receipt after joining: once approved, moved up from the waitlist, or turned down before. */
    public function sendReceipt(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        $this->authorizeOwn($request, $participant);
        $method = trim((string) $request->input('payment_method', ''));
        $reference = trim((string) $request->input('reference', ''));
        $receipt = $request->file('receipt') ?? (is_string($request->input('receipt')) ? $request->input('receipt') : null);

        if ($method === 'cash') {
            return $this->fieldError('payment_method', 'Pay cash to the host. They record it when they get it.');
        }

        if ($problem = $this->fees->problem($session, $method, $reference, $receipt, (int) $request->user()->id)) {
            return $this->fieldError(...$problem);
        }

        return $this->change($request, $session, function () use ($request, $session, $participant, $method, $reference, $receipt): string {
            $payment = $this->fees->send($session, $participant, $request->user(), $method, $reference, $receipt);
            $this->auditLog->log('open_play.fee.submitted', $payment, (int) $session->tenant_id, $request->user(), null, $payment->only(['amount', 'method', 'reference_number']));

            return 'Payment sent. The host checks your receipt next.';
        });
    }

    /** The screenshot, for the player who sent it and whoever handles the session's money. */
    public function receipt(Request $request, OpenPlaySession $session, OpenPlayFeePayment $payment): Response
    {
        $viewer = (int) $request->user()->id;
        $isAllowed = (int) $payment->open_play_session_id === (int) $session->id
            && ((int) $payment->payer_id === $viewer || EventMoneyAccess::canRecord($session, $viewer));

        return ($isAllowed ? $this->receipts->respond($payment->receipt_path, $payment->receipt_url) : null)
            ?? $this->errorResponse("This receipt isn't available.", code: Response::HTTP_NOT_FOUND);
    }

    /** Every payment for the session, for whoever handles its money. */
    public function payments(Request $request, OpenPlaySession $session): JsonResponse
    {
        if (! EventMoneyAccess::canRecord($session, (int) $request->user()->id)) {
            return $this->errorResponse("Only the people who handle this session's money can see its payments.", code: Response::HTTP_FORBIDDEN);
        }

        $filters = $this->paymentFilters($request);
        $page = SessionPaymentsView::query($session, $filters)->paginate((int) ($filters['per_page'] ?? 20));

        return $this->successResponse(
            data: collect($page->items())->map(fn (OpenPlayFeePayment $payment): array => SessionPaymentsView::row($session, $payment))->all(),
            meta: [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'summary' => SessionPaymentsView::summary($session),
            ],
        );
    }

    /** The same list as a spreadsheet file. */
    public function exportPayments(Request $request, OpenPlaySession $session): StreamedResponse|JsonResponse
    {
        if (! EventMoneyAccess::canRecord($session, (int) $request->user()->id)) {
            return $this->errorResponse("Only the people who handle this session's money can see its payments.", code: Response::HTTP_FORBIDDEN);
        }

        $filters = $this->paymentFilters($request);
        $this->auditLog->log('open_play.payments.exported', $session, (int) $session->tenant_id, $request->user());

        return response()->streamDownload(
            fn () => SessionPaymentsView::writeCsv($session, $filters),
            "session-{$session->id}-payments.csv",
            ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store, max-age=0'],
        );
    }

    /** @return array<string, mixed> */
    private function paymentFilters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['pending', 'confirmed', 'rejected', 'refunded'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
    }

    /** @param  callable(): string  $change  Makes the change and says what happened. */
    private function change(Request $request, OpenPlaySession $session, callable $change, int $code = Response::HTTP_OK): JsonResponse
    {
        try {
            $message = $change();
        } catch (RuntimeException $e) {
            // Database errors are RuntimeExceptions too; those go to the error handler.
            throw_unless($e::class === RuntimeException::class, $e);

            return $this->errorResponse($e->getMessage(), code: Response::HTTP_CONFLICT);
        }

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
            message: $message,
            code: $code,
        );
    }

    private function authorizeOwn(Request $request, OpenPlayParticipant $participant): void
    {
        abort_unless($participant->contactId() === (int) $request->user()->id, Response::HTTP_FORBIDDEN, "This isn't your registration.");
    }

    private function isMember(OpenPlaySession $session, int $userId): bool
    {
        return $session->organizer_type === 'community'
            ? DB::table('club_members')->where('club_id', $session->organizer_id)->where('user_id', $userId)->where('status', 'active')->exists()
            : DB::table('tenant_users')->where('tenant_id', $session->tenant_id)->where('user_id', $userId)->where('status', 'active')->exists();
    }

    /**
     * @param  list<string>  $presence
     * @return array<string, list<mixed>>
     */
    private function guestRules(string $field, array $presence): array
    {
        return [
            $field => [...$presence, 'string', 'min:2', 'max:80'],
            'level' => ['nullable', Rule::in(SkillGroups::LEVELS)],
        ];
    }

    /** @return array<string, string> */
    private function guestMessages(string $field): array
    {
        return [
            "{$field}.required" => "Enter the guest's name.",
            "{$field}.required_without" => "Choose a player, or enter a guest's name.",
            "{$field}.*" => 'Use a name between 2 and 80 letters.',
            'player_id.required_without' => "Choose a player, or enter a guest's name.",
            'level.*' => 'Choose a skill level.',
        ];
    }

    private function fieldError(string $field, string $message): JsonResponse
    {
        return $this->errorResponse('The given data was invalid.', errors: [$field => [$message]], code: Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
