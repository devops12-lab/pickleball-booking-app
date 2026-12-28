<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\GoogleAuthTokenRequest;
use App\Http\Traits\ApiResponse;
use App\Models\OrganizerApplication;
use App\Models\User;
use App\Models\UserAuthProvider;
use App\Models\UserSuspension;
use App\Services\AuditLogService;
use App\Services\Auth\AccountProvisioningService;
use App\Services\Auth\GoogleAuthenticationService;
use App\Services\Auth\MfaService;
use App\Support\Compat\MePayload;
use App\Support\Compat\PlatformView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Session-based auth shaped like the contract the CourtFlex SPA already speaks
 * (`Me` in packages/api/src/types.ts). The role-scoped controllers under
 * Auth/ hand out bearer tokens; this one relies on Sanctum's SPA cookies so the
 * frontend never has to store a token in JavaScript.
 */
class AuthController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AuditLogService $auditLogs,
        private readonly GoogleAuthenticationService $googleAuth,
        private readonly AccountProvisioningService $provisioning,
        private readonly MfaService $mfa,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $normalizedEmail = strtolower(trim($validated['email']));
        $existingUser = User::query()->where('email', $normalizedEmail)->first();

        if ($existingUser !== null && $existingUser->isGoogleAuthUser()) {
            $this->auditLogs->log(
                action: 'auth.provider_mismatch',
                user: $existingUser,
                oldValues: [
                    'email' => $normalizedEmail,
                    'expected_provider' => User::AUTH_PROVIDER_GOOGLE,
                    'attempted_provider' => User::AUTH_PROVIDER_PASSWORD,
                ],
            );

            $message = 'This account was registered with Google. Please sign in with Google.';

            return $this->errorResponse(
                message: $message,
                errors: [
                    'email' => [$message],
                    'code' => ['auth_provider_google_only'],
                ],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // Emails are stored lower-case: match the same way here, so "Ben@…" from a phone's
        // auto-capitalised keyboard signs in on every database, not only case-insensitive ones.
        if (! Auth::guard('web')->attempt(['email' => $normalizedEmail, 'password' => $validated['password']])) {
            $this->auditLogs->log(
                action: 'auth.failed',
                user: $existingUser,
                oldValues: ['email' => $normalizedEmail],
            );

            return $this->errorResponse(
                message: "That email and password don't match. Check them, or reset your password.",
                errors: ['email' => ["That email and password don't match. Check them, or reset your password."]],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        /** @var User $user */
        $user = $request->user();

        // Sysadmin accounts sign in exclusively through the backend Blade panel (/sysadmin/login),
        // keeping their session completely isolated from the CourtFlex frontend SPA.
        if ($user->isSysadmin() && ! $user->isAdmin()) {
            $this->auditLogs->log(
                action: 'auth.sysadmin_spa_blocked',
                user: $user,
            );

            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return $this->errorResponse(
                message: 'System Operations Administrators must sign in at the backend Sysadmin Panel (/sysadmin/login).',
                code: Response::HTTP_FORBIDDEN,
            );
        }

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

        $refusal = $this->mfa->refusal($user, $request->input('mfa_code'));

        if ($refusal !== null) {
            if ($request->filled('mfa_code')) {
                $this->auditLogs->log(action: 'auth.mfa_failed', user: $user);
            }

            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return $this->errorResponse(
                message: $refusal,
                errors: ['mfa_code' => [$refusal]],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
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
        if (in_array('admin', $me['global_roles'] ?? [], true)) {
            return 'admin';
        }

        if (in_array('sysadmin', $me['global_roles'] ?? [], true)) {
            return 'sysadmin';
        }

        if (($me['is_organizer'] ?? false) === true) {
            return 'organizer';
        }

        if (($me['pending_owner'] ?? false) === true) {
            return 'owner';
        }

        $memberships = is_array($me['memberships'] ?? null) ? $me['memberships'] : [];
        $roles = array_map(
            fn ($membership): string => is_array($membership) ? (string) ($membership['role_key'] ?? '') : '',
            $memberships,
        );

        if (in_array('owner', $roles, true)) {
            return 'owner';
        }

        if (in_array('organizer', $roles, true)) {
            return 'organizer';
        }

        return $roles === [] ? 'player' : 'staff';
    }

    /**
     * Authenticate or register via Google Identity Services ID token (SPA session).
     */
    public function google(GoogleAuthTokenRequest $request): JsonResponse
    {
        if (! config('services.google.enabled', false)) {
            return $this->errorResponse(
                message: 'Google sign-in is currently disabled.',
                code: Response::HTTP_FORBIDDEN,
            );
        }

        try {
            $googleUser = $this->googleAuth->verifyIdToken((string) $request->validated('id_token'));
        } catch (InvalidArgumentException $e) {
            Log::notice('Google sign-in was refused', ['reason' => $e->getMessage()]);

            return $this->errorResponse(
                message: "We couldn't confirm your Google account. Try signing in with Google again.",
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $role = $this->normalizeGoogleRole($request->input('role'));
        $intent = $this->normalizeGoogleIntent($request->input('intent'));

        return $this->completeGoogleLogin($request, $googleUser, $role, $intent);
    }

    /**
     * Redirect (or return the redirect URL) to Google's OAuth 2.0 consent screen via Socialite.
     */
    public function googleRedirect(Request $request): JsonResponse|RedirectResponse
    {
        if (! config('services.google.enabled', false)) {
            return $this->errorResponse(
                message: 'Google sign-in is currently disabled.',
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $role = $this->normalizeGoogleRole($request->query('role'));
        $intent = $request->query('intent') === 'register' ? 'register' : 'login';
        $state = base64_encode((string) json_encode(['role' => $role, 'intent' => $intent]));

        $redirect = Socialite::driver('google')
            ->stateless()
            ->scopes(['openid', 'profile', 'email'])
            ->with(['state' => $state])
            ->redirect();

        if ($request->expectsJson()) {
            return $this->successResponse(
                data: ['redirect_url' => $redirect->getTargetUrl()],
                message: 'Google OAuth redirect URL generated.',
            );
        }

        return $redirect;
    }

    /**
     * Handle Google OAuth 2.0 callback via Socialite.
     */
    public function googleCallback(Request $request): JsonResponse|RedirectResponse
    {
        $frontendUrl = rtrim((string) config('app.frontend_url', config('app.url', '')), '/');

        if (! config('services.google.enabled', false)) {
            if ($request->expectsJson()) {
                return $this->errorResponse(
                    message: 'Google sign-in is currently disabled.',
                    code: Response::HTTP_FORBIDDEN,
                );
            }

            return redirect()->away($frontendUrl.'/login?error=google_disabled');
        }

        $stateRaw = $request->query('state');
        $state = is_string($stateRaw) ? json_decode((string) base64_decode($stateRaw, true), true) : null;
        $role = $this->normalizeGoogleRole(is_array($state) ? ($state['role'] ?? null) : null);
        $intent = $this->normalizeGoogleIntent(is_array($state) ? ($state['intent'] ?? null) : null);
        $originPath = $this->googleOriginPath($intent, $role);

        if ($request->filled('error')) {
            if ($request->expectsJson()) {
                return $this->errorResponse(
                    message: 'Google sign-in was cancelled or denied.',
                    code: Response::HTTP_FORBIDDEN,
                );
            }

            return redirect()->away($frontendUrl.$originPath.'?error=google_denied');
        }

        try {
            $socialiteUser = Socialite::driver('google')->stateless()->user();
        } catch (Throwable) {
            if ($request->expectsJson()) {
                return $this->errorResponse(
                    message: 'Unable to authenticate with Google. Please try again.',
                    code: Response::HTTP_UNAUTHORIZED,
                );
            }

            return redirect()->away($frontendUrl.$originPath.'?error=google_failed');
        }

        $email = strtolower(trim((string) $socialiteUser->getEmail()));
        $raw = is_array($socialiteUser->user ?? null) ? $socialiteUser->user : [];
        $emailVerified = ! array_key_exists('email_verified', $raw) || (bool) $raw['email_verified'];

        $googleUser = [
            'id' => (string) $socialiteUser->getId(),
            'email' => $email,
            'name' => (string) ($socialiteUser->getName() ?: $socialiteUser->getNickname() ?: 'Google User'),
            'avatar' => $socialiteUser->getAvatar(),
            'email_verified' => $emailVerified,
        ];

        $response = $this->completeGoogleLogin($request, $googleUser, $role, $intent);

        if (! $request->expectsJson()) {
            if ($response->getStatusCode() === Response::HTTP_ACCEPTED && $role === 'organizer') {
                return redirect()->away($frontendUrl.'/join/organizer?google_status=pending');
            }

            if ($response->getStatusCode() >= 400) {
                $payload = $response->getData(true);
                $errorCode = is_array($payload) && is_string($payload['errors']['code'][0] ?? null)
                    ? $payload['errors']['code'][0]
                    : 'google_unauthorized';

                return redirect()->away($frontendUrl.$originPath.'?error='.$errorCode);
            }

            if ($role === 'owner' && ($request->user()?->tenantUsers()->count() ?? 0) === 0) {
                return redirect()->away($frontendUrl.'/join/owner?google=1');
            }

            return redirect()->away($frontendUrl.'/login');
        }

        return $response;
    }

    private function normalizeGoogleRole(mixed $role): string
    {
        return in_array($role, ['player', 'owner', 'organizer'], true) ? (string) $role : 'player';
    }

    private function normalizeGoogleIntent(mixed $intent): string
    {
        return $intent === 'register' ? 'register' : 'login';
    }

    private function googleOriginPath(string $intent, string $role): string
    {
        if ($intent !== 'register') {
            return '/login';
        }

        return match ($role) {
            'owner' => '/join/owner',
            'organizer' => '/join/organizer',
            default => '/register',
        };
    }

    /**
     * Resolve or provision the account from verified Google identity claims,
     * enforce login/register existence rules and account/role restrictions,
     * and start a Sanctum SPA web session.
     *
     * @param  array{id: string, email: string, name: string, avatar: ?string, email_verified: bool}  $googleUser
     */
    private function completeGoogleLogin(Request $request, array $googleUser, string $role = 'player', string $intent = 'login'): JsonResponse
    {
        if ($googleUser['email'] === '' || ! $googleUser['email_verified']) {
            return $this->errorResponse(
                message: 'Your Google account email must be verified to sign in.',
                errors: ['code' => ['google_unverified_email']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $provider = UserAuthProvider::query()
            ->where('provider', 'google')
            ->where('provider_user_id', $googleUser['id'])
            ->first();

        $user = $provider?->user ?? User::query()->where('email', $googleUser['email'])->first();

        // Strict existence checks by intent:
        // - Login requires an already-registered account.
        // - Register rejects an email / Google account that already exists.
        if ($intent === 'login' && $user === null) {
            $this->auditLogs->log(
                action: 'auth.google_not_registered',
                oldValues: ['email' => $googleUser['email']],
            );

            return $this->errorResponse(
                message: 'This Google account is not yet registered. Please register first.',
                errors: ['code' => ['google_not_registered']],
                code: Response::HTTP_NOT_FOUND,
            );
        }

        if ($intent === 'register' && $user !== null) {
            $this->auditLogs->log(
                action: 'auth.google_already_exists',
                user: $user,
                oldValues: ['email' => $googleUser['email']],
            );

            return $this->errorResponse(
                message: 'This email is already registered. Please sign in instead.',
                errors: ['code' => ['google_already_exists']],
                code: Response::HTTP_CONFLICT,
            );
        }

        if ($user !== null) {
            // Admin and System Admin accounts are strictly email & password only.
            if ($user->isAdmin() || $user->isSysadmin()) {
                $this->auditLogs->log(
                    action: 'auth.google_denied_admin',
                    user: $user,
                );

                return $this->errorResponse(
                    message: 'Admin and System Admin accounts must sign in with email and password.',
                    errors: ['code' => ['google_admin_blocked']],
                    code: Response::HTTP_FORBIDDEN,
                );
            }

            if ($user->organizer_status !== null && $user->organizer_status !== 'approved') {
                return $this->errorResponse(
                    message: 'Your organizer account is waiting for approval. '.PlatformView::supportLine(),
                    errors: ['code' => ['google_pending_approval']],
                    code: Response::HTTP_FORBIDDEN,
                );
            }

            if (! $user->isActive()) {
                $suspension = UserSuspension::query()
                    ->where('user_id', $user->id)
                    ->whereNull('lifted_at')
                    ->latest('id')
                    ->first();

                $message = 'This account is suspended.';
                if ($suspension !== null) {
                    $message .= ' Reason: '.$suspension->reason;
                }

                return $this->errorResponse(
                    message: $message.' '.PlatformView::supportLine(),
                    errors: ['code' => ['google_suspended']],
                    code: Response::HTTP_FORBIDDEN,
                );
            }

            if (! $user->isGoogleAuthUser() || $provider === null) {
                $this->auditLogs->log(
                    action: 'auth.google_provider_mismatch',
                    user: $user,
                    oldValues: [
                        'email' => $googleUser['email'],
                        'expected_provider' => $user->auth_provider ?? User::AUTH_PROVIDER_PASSWORD,
                        'attempted_provider' => User::AUTH_PROVIDER_GOOGLE,
                    ],
                );

                return $this->errorResponse(
                    message: 'This account was registered with email and password. Please sign in with your email and password instead.',
                    errors: ['code' => ['google_provider_mismatch']],
                    code: Response::HTTP_FORBIDDEN,
                );
            }

            if ($user->email_verified_at === null && ! $user->isPendingOwnerSignup()) {
                $user->update(['email_verified_at' => now()]);
            }
        } else {
            if ($role === 'organizer') {
                $user = User::create([
                    'name' => $googleUser['name'],
                    'email' => $googleUser['email'],
                    'avatar' => $googleUser['avatar'],
                    'password' => Hash::make(Str::random(32)),
                    'auth_provider' => User::AUTH_PROVIDER_GOOGLE,
                    'google_id' => $googleUser['id'],
                    'account_status' => 'active',
                    'email_verified_at' => now(),
                    'organizer_status' => 'pending',
                ]);

                UserAuthProvider::create([
                    'user_id' => $user->id,
                    'provider' => 'google',
                    'provider_user_id' => $googleUser['id'],
                    'provider_email' => $googleUser['email'],
                    'avatar' => $googleUser['avatar'],
                ]);

                OrganizerApplication::create([
                    'user_id' => $user->id,
                    'community_name' => $googleUser['name']."'s Club",
                    'community_type' => 'club',
                    'city' => 'Pending',
                    'province' => 'Pending',
                    'about' => 'Registered via Google.',
                    'status' => 'pending',
                ]);

                return $this->successResponse(
                    data: ['status' => 'pending', 'email' => $user->email],
                    message: 'Organizer application submitted. Waiting for Admin approval.',
                    code: Response::HTTP_ACCEPTED,
                );
            }

            if ($role === 'owner') {
                $user = User::create([
                    'name' => $googleUser['name'],
                    'email' => $googleUser['email'],
                    'avatar' => $googleUser['avatar'],
                    'password' => Hash::make(Str::random(32)),
                    'auth_provider' => User::AUTH_PROVIDER_GOOGLE,
                    'signup_intent' => User::SIGNUP_INTENT_OWNER,
                    'google_id' => $googleUser['id'],
                    'account_status' => 'active',
                    // email_verified_at intentionally omitted — owner must verify via 6-digit code
                ]);

                UserAuthProvider::create([
                    'user_id' => $user->id,
                    'provider' => 'google',
                    'provider_user_id' => $googleUser['id'],
                    'provider_email' => $googleUser['email'],
                    'avatar' => $googleUser['avatar'],
                ]);
            } else {
                $user = $this->provisioning->provisionPlayer([
                    'name' => $googleUser['name'],
                    'email' => $googleUser['email'],
                    'avatar' => $googleUser['avatar'],
                ], $googleUser);
            }
        }

        Auth::guard('web')->login($user);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $me = MePayload::for($user);

        $this->auditLogs->log(
            action: 'auth.google.success',
            user: $user,
            newValues: ['role' => $this->sessionRole($me)],
        );

        return $this->successResponse(
            data: $me,
            message: 'Signed in with Google.',
        );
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
