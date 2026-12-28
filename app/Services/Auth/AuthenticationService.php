<?php

namespace App\Services\Auth;

use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthenticationService
{
    public function __construct(
        protected RoleAuthenticationService $roleAuthService,
        protected TokenManagementService $tokenService,
        protected AuditLogService $auditLogService,
        protected MfaService $mfa
    ) {}

    /**
     * Authenticate user credentials against a specific role portal.
     *
     * An account with two-step sign-in is refused on every portal unless its code is given.
     *
     * @throws AuthenticationException|AuthorizationException|ValidationException
     */
    public function attempt(string $email, string $password, string $role, ?int $tenantId = null, ?string $mfaCode = null): User
    {
        $user = User::where('email', strtolower(trim($email)))->first();

        if ($user !== null && $user->isGoogleAuthUser()) {
            $this->auditLogService->log(
                action: 'auth.provider_mismatch',
                user: $user,
                oldValues: [
                    'email' => $email,
                    'attempted_role' => $role,
                    'expected_provider' => User::AUTH_PROVIDER_GOOGLE,
                    'attempted_provider' => User::AUTH_PROVIDER_PASSWORD,
                ]
            );

            throw new AuthorizationException('This account was registered with Google. Please sign in with Google.');
        }

        if (! $user || ! Hash::check($password, $user->password)) {
            $this->auditLogService->log(
                action: 'auth.failed',
                user: $user,
                oldValues: ['email' => $email, 'attempted_role' => $role]
            );

            throw new AuthenticationException('Invalid email or password provided.');
        }

        if (! $user->isActive()) {
            throw new AuthorizationException('Your account is currently inactive or suspended. Please contact support.');
        }

        if (! $this->roleAuthService->canAuthenticateAs($user, $role, $tenantId)) {
            $this->auditLogService->log(
                action: 'auth.role_denied',
                user: $user,
                oldValues: ['attempted_role' => $role]
            );

            throw new AuthorizationException("Access denied: Your account is not authorized as [{$role}].");
        }

        $refusal = $this->mfa->refusal($user, $mfaCode);

        if ($refusal !== null) {
            if ($mfaCode !== null) {
                $this->auditLogService->log(
                    action: 'auth.mfa_failed',
                    user: $user,
                    oldValues: ['attempted_role' => $role]
                );
            }

            throw ValidationException::withMessages(['mfa_code' => [$refusal]]);
        }

        $this->auditLogService->log(
            action: 'auth.success',
            user: $user,
            newValues: ['role' => $role]
        );

        return $user;
    }

    /**
     * Build the standardized CourtFlex authentication response envelope.
     */
    public function buildAuthResponse(User $user, string $activeRole, ?int $tenantId = null, string $message = 'Authentication successful.'): array
    {
        $token = $this->tokenService->createRoleToken($user, $activeRole);

        // Determine active context if tenantId provided or found on user's memberships
        $context = null;
        if ($tenantId) {
            $tenant = Tenant::find($tenantId);
            if ($tenant) {
                $context = [
                    'tenant_id' => $tenant->id,
                    'tenant_name' => $tenant->name,
                    'tenant_slug' => $tenant->slug,
                ];
            }
        } elseif (in_array($activeRole, ['owner', 'staff'])) {
            $firstTenantUser = $user->tenantUsers()->with('tenant')->where('status', 'active')->first();
            if ($firstTenantUser?->tenant) {
                $context = [
                    'tenant_id' => $firstTenantUser->tenant->id,
                    'tenant_name' => $firstTenantUser->tenant->name,
                    'tenant_slug' => $firstTenantUser->tenant->slug,
                ];
            }
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'account_status' => $user->account_status,
                'available_roles' => $user->getAvailableRoles(),
                'active_role' => $activeRole,
            ],
            'access_token' => $token,
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => config('sanctum.expiration') ? ((int) config('sanctum.expiration') * 60) : null,
            'permissions' => $this->getEffectivePermissions($user, $activeRole, $tenantId),
            'context' => $context,
        ];
    }

    /**
     * Get effective permission slugs for the user in the active role.
     */
    protected function getEffectivePermissions(User $user, string $activeRole, ?int $tenantId = null): array
    {
        return $user->getPermissions($tenantId);
    }
}
