<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesPlatformAdmin;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OrganizerApplication;
use App\Models\User;
use App\Services\Mail\EmailSettingsService;
use App\Support\Compat\AdminView;
use App\Support\Compat\PlatformView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Super Admin: the organizer sign-up queue.
 *
 * A new organizer account stays pending (it cannot sign in) until it is approved
 * here. A decline needs a reason, and every decision is audited.
 */
class AdminOrganizerController extends Controller
{
    use ApiResponse, AuthorizesPlatformAdmin;

    private const STATUSES = ['pending', 'approved', 'rejected'];

    public function __construct(private readonly EmailSettingsService $mail) {}

    /**
     * `GET /admin/organizer-applications?status=pending&q=`
     */
    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $status = trim((string) $request->query('status', 'pending'));
        $q = mb_strtolower(trim((string) $request->query('q', '')));

        // An application leaves the queue with the account it belongs to.
        $liveAccount = fn ($query) => $query->where(
            fn ($row) => $row->whereNull('account_status')->orWhere('account_status', '!=', 'deleted')
        );

        $rows = OrganizerApplication::query()
            ->with(['user', 'reviewer'])
            ->whereHas('user', $liveAccount)
            ->when(in_array($status, self::STATUSES, true), fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->get()
            ->filter(function (OrganizerApplication $application) use ($q): bool {
                if ($q === '') {
                    return true;
                }

                return collect([
                    $application->community_name,
                    $application->city,
                    $application->province,
                    $application->user?->name,
                    $application->user?->email,
                ])->contains(fn (?string $value): bool => str_contains(mb_strtolower((string) $value), $q));
            })
            ->map(fn (OrganizerApplication $application): array => self::row($application))
            ->values();

        $counts = OrganizerApplication::query()
            ->whereHas('user', $liveAccount)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return $this->successResponse(data: [
            'applications' => $rows,
            'counts' => [
                'pending' => (int) ($counts['pending'] ?? 0),
                'approved' => (int) ($counts['approved'] ?? 0),
                'rejected' => (int) ($counts['rejected'] ?? 0),
            ],
        ]);
    }

    /**
     * `POST /admin/organizer-applications/{application}/decision`
     *
     * body: { decision: "approve"|"reject", reason?: string }
     */
    public function decide(Request $request, OrganizerApplication $application): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $decision = (string) $request->input('decision', '');
        $reason = trim((string) $request->input('reason', ''));

        $errors = [];

        if (! in_array($decision, ['approve', 'reject'], true)) {
            $errors['decision'][] = 'Choose approve or decline.';
        }

        if ($decision === 'reject' && mb_strlen($reason) < 10) {
            $errors['reason'][] = 'Give a reason of at least 10 characters. The applicant sees it.';
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if (! $application->isPending()) {
            return $this->errorResponse(
                message: 'This application was already reviewed.',
                code: Response::HTTP_CONFLICT,
            );
        }

        /** @var User|null $user */
        $user = $application->user;

        if ($user === null) {
            return $this->errorResponse(
                message: 'The applicant account no longer exists.',
                code: Response::HTTP_NOT_FOUND,
            );
        }

        $approved = $decision === 'approve';

        DB::transaction(function () use ($application, $user, $approved, $reason): void {
            $application->forceFill([
                'status' => $approved ? 'approved' : 'rejected',
                'review_note' => $approved ? null : $reason,
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ])->save();

            $user->forceFill([
                'organizer_status' => $approved ? 'approved' : 'rejected',
                'account_status' => $approved ? 'active' : 'pending',
                'organizer_approved_at' => $approved ? now() : null,
                // A Super Admin reviewed the person, so the address counts as confirmed.
                'email_verified_at' => $approved ? ($user->email_verified_at ?? now()) : $user->email_verified_at,
            ])->save();
        });

        AdminView::writeAudit(
            action: $approved ? 'organizer.approved' : 'organizer.rejected',
            summary: ($approved ? 'Approved ' : 'Declined ').$application->community_name."'s organizer account",
            type: 'organizer',
            id: (int) $application->id,
            name: (string) $application->community_name,
            reason: $approved ? null : $reason,
        );

        $this->mail->trySend(
            $user->email,
            $approved ? 'You are approved as a CourtFlex organizer' : 'Your CourtFlex organizer application',
            $approved
                ? [
                    "Hi {$user->name},",
                    "{$application->community_name} is approved. Your organizer account is open: sign in with this email and start your first club.",
                    'You can now create community clubs, host sessions and run tournaments.',
                    PlatformView::supportLine(),
                ]
                : [
                    "Hi {$user->name},",
                    "We could not approve {$application->community_name} this time.",
                    "Reason: {$reason}",
                    'You can apply again later with the same questions answered differently, or reply to this email.',
                    PlatformView::supportLine(),
                ],
        );

        $application->refresh()->load(['user', 'reviewer']);

        return $this->successResponse(
            data: self::row($application),
            message: $approved ? 'Organizer approved. They can sign in now.' : 'Application declined.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(OrganizerApplication $application): array
    {
        $user = $application->user;

        return [
            'id' => (string) $application->id,
            'reference' => OrganizerSignupController::reference($application),
            'status' => $application->status,
            'community_name' => $application->community_name,
            'community_type' => $application->community_type,
            'city' => $application->city,
            'province' => $application->province,
            'about' => $application->about,
            'experience' => $application->experience,
            'social_link' => $application->social_link,
            'submitted_at' => $application->created_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'review_note' => $application->review_note,
            'reviewed_by' => $application->reviewer?->name,
            'applicant' => [
                'id' => $user === null ? null : (string) $user->id,
                'name' => $user?->name,
                'email' => $user?->email,
                'phone' => $user?->phone,
                'avatar_url' => \App\Support\Compat\Contract::avatarUrl($user?->avatar),
                'account_status' => $user?->account_status,
            ],
        ];
    }
}
