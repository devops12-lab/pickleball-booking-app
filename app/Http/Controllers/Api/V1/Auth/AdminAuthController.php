<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\AdminLoginRequest;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Traits\ApiResponse;
use App\Services\Auth\AuthenticationService;
use App\Services\Auth\PasswordResetService;
use App\Services\Auth\TokenManagementService;
use App\Services\Auth\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class AdminAuthController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected AuthenticationService $authService,
        protected TokenManagementService $tokenService,
        protected TotpService $totpService
    ) {}

    /**
     * System Admin authentication (Email & password only. No Google allowed).
     */
    public function login(AdminLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = $this->authService->attempt(
            email: $validated['email'],
            password: $validated['password'],
            role: 'admin'
        );

        if ($user->mfa_enabled) {
            $code = (string) ($validated['mfa_code'] ?? '');

            if ($code === '') {
                return $this->errorResponse(
                    message: 'MFA challenge required. Please provide a valid 6-digit MFA code.',
                    code: Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            if (! $this->totpService->verify((string) $user->mfa_secret, $code)) {
                return $this->errorResponse(
                    message: 'Invalid MFA code provided.',
                    errors: ['mfa_code' => ['The provided MFA code is invalid or expired.']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        $response = $this->authService->buildAuthResponse(
            user: $user,
            activeRole: 'admin',
            message: 'Admin authentication successful.'
        );

        return $this->successResponse(
            data: $response,
            message: 'Admin authentication successful.'
        );
    }

    /**
     * Get authenticated System Admin profile.
     */
    public function me(Request $request): JsonResponse
    {
        return $this->successResponse(
            data: [
                'user' => [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'avatar' => $request->user()->avatar,
                    'mfa_enabled' => $request->user()->mfa_enabled,
                    'is_admin' => true,
                    'active_role' => 'admin',
                    'available_roles' => $request->user()->getAvailableRoles(),
                ],
                'permissions' => $request->user()->getPermissions(),
            ],
            message: 'Admin profile retrieved.'
        );
    }

    /**
     * Admin logout.
     */
    public function logout(Request $request): JsonResponse
    {
        $this->tokenService->revokeCurrentToken($request->user());

        return $this->successResponse(message: 'System Admin logged out successfully.');
    }

    /**
     * Revoke all admin sessions across all devices.
     */
    public function revokeAll(Request $request): JsonResponse
    {
        $this->tokenService->revokeAllTokens($request->user());

        return $this->successResponse(message: 'All device sessions have been revoked successfully.');
    }

    /**
     * Change password for authenticated system admin.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        $user->update([
            'password' => Hash::make($request->validated('password')),
        ]);

        // Revoke all tokens except the current one so other sessions are invalidated.
        $currentToken = $user->currentAccessToken();
        if ($currentToken && method_exists($currentToken, 'getKey')) {
            $user->tokens()->where('id', '!=', $currentToken->getKey())->delete();
        } else {
            $user->tokens()->delete();
        }

        return $this->successResponse(message: 'Password changed successfully.');
    }

    /**
     * Admin forgot password.
     */
    public function forgotPassword(ForgotPasswordRequest $request, PasswordResetService $resetService): JsonResponse
    {
        $resetService->sendResetToken($request->validated('email'));

        return $this->successResponse(
            data: ['reset_token_sent' => true],
            message: 'Password reset link has been dispatched to your email.'
        );
    }

    /**
     * Admin reset password.
     */
    public function resetPassword(ResetPasswordRequest $request, PasswordResetService $resetService): JsonResponse
    {
        $validated = $request->validated();
        $success = $resetService->resetPassword($validated['email'], $validated['token'], $validated['password']);

        if (! $success) {
            return $this->errorResponse(
                message: 'Invalid or expired password reset token.',
                errors: ['token' => ['The password reset token is invalid.']]
            );
        }

        return $this->successResponse(
            message: 'Password has been reset successfully. Please log in with your new credentials.'
        );
    }
}
