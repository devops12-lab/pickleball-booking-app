<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OrganizerApplication;
use App\Models\User;
use App\Models\UserSuspension;
use App\Services\AuditLogService;
use App\Support\Compat\MePayload;
use App\Support\Compat\PlatformView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session-based auth shaped like the contract the CourtFlex SPA already speaks
 * (`Me` in packages/api/src/types.ts). The role-scoped controllers under
 * Auth/ hand out bearer tokens; this one relies on Sanctum's SPA cookies so the
 * frontend never has to store a token in JavaScript.
 */
class AuthController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly AuditLogService $auditLogs) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attempt($validated)) {
            $email = strtolower(trim($validated['email']));

            $this->auditLogs->log(
                action: 'auth.failed',
                user: User::query()->where('email', $email)->first(),
                oldValues: ['email' => $email],
            );

            return $this->errorResponse(
                message: 'These credentials do not match our records.',
                errors: ['email' => ['These credentials do not match our records.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        /** @var User $user */
        $user = $request->user();

        // Organizer accounts open only after a Super Admin approves the application.
        if ($user->organizer_status !== null && $user->organizer_status !== 'approved') {
            $this->auditLogs->log(
                action: 'auth.organizer_unapproved',
                user: $user,
                oldValues: ['status' => $user->organizer_status],
            );

            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            $message = $user->organizer_status === 'pending'
                ? 'Your organizer account is waiting for approval. We will email you as soon as it is reviewed.'
                : 'Your organizer application was not approved.';

            if ($user->organizer_status === 'rejected') {
                $note = OrganizerApplication::query()
                    ->where('user_id', $user->id)
                    ->latest('id')
                    ->value('review_note');

                if (is_string($note) && $note !== '') {
                    $message .= ' Reason: '.$note;
                } else {
                    $message .= ' Apply again any time.';
                }
            }

            return $this->errorResponse(
                message: $message.' '.PlatformView::supportLine(),
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if (! $user->isActive()) {
            $suspension = UserSuspension::query()
                ->where('user_id', $user->id)
                ->whereNull('lifted_at')
                ->latest('id')
                ->first();

            $this->auditLogs->log(
                action: 'auth.suspended',
                user: $user,
                oldValues: ['reason' => $suspension?->reason],
            );

            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            $message = 'This account is suspended.';

            if ($suspension !== null) {
                $message .= ' Reason: '.$suspension->reason;
            }

            $message .= ' '.PlatformView::supportLine();

            return $this->errorResponse(
                message: $message,
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $me = MePayload::for($user);

        $this->auditLogs->log(
            action: 'auth.success',
            user: $user,
            newValues: ['role' => $this->sessionRole($me)],
        );

        return $this->successResponse(
            data: $me,
            message: 'Signed in.'
        );
    }

    /**
     * The role this session opens into. Shared sign-in has no role field, so the
     * entry records the role the account was actually taken to.
     *
     * @param  array<string, mixed>  $me
     */
    private function sessionRole(array $me): string
    {
        if (in_array('super_admin', $me['global_roles'] ?? [], true)) {
            return 'system_admin';
        }

        if (in_array('sysadmin', $me['global_roles'] ?? [], true)) {
            return 'sysadmin';
        }

        if (($me['is_organizer'] ?? false) === true) {
            return 'club_manager';
        }

        $memberships = is_array($me['memberships'] ?? null) ? $me['memberships'] : [];
        $roles = array_map(
            fn ($membership): string => is_array($membership) ? (string) ($membership['role_key'] ?? '') : '',
            $memberships,
        );

        if (in_array('owner', $roles, true)) {
            return 'owner';
        }

        if (in_array('manager', $roles, true)) {
            return 'club_manager';
        }

        return $roles === [] ? 'player' : 'staff';
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $this->successResponse(message: 'Signed out.');
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->successResponse(data: MePayload::for($user));
    }
}
