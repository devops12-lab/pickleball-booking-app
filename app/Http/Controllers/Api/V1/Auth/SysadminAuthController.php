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

class SysadminAuthController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected AuthenticationService $authService,
        protected TokenManagementService $tokenService,
        protected TotpService $totpService
    ) {}

    /**
     * System Operations Administrator authentication (Email & password only).
     */
    public function login(AdminLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = $this->authService->attempt(
            email: $validated['email'],
            password: $validated['password'],
            role: 'sysadmin'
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
            activeRole: 'sysadmin',
            message: 'System Operations Administrator authentication successful.'
        );

        return $this->successResponse(
            data: $response,
            message: 'System Operations Administrator authentication successful.'
        );
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->successResponse(
            data: [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar' => $user->avatar,
                    'mfa_enabled' => $user->mfa_enabled,
                    'is_sysadmin' => true,
                    'active_role' => 'sysadmin',
                    'available_roles' => $user->getAvailableRoles(),
                ],
                'permissions' => $user->getPermissions(),
            ],
            message: 'System Administrator profile retrieved.'
        );
    }

    public function logout(Request $request): JsonResponse
    {
        $this->tokenService->revokeCurrentToken($request->user());

        return $this->successResponse(message: 'System Administrator logged out successfully.');
    }

    public function revokeAll(Request $request): JsonResponse
    {
        $this->tokenService->revokeAllTokens($request->user());

        return $this->successResponse(message: 'All sessions revoked.');
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! Hash::check((string) $request->validated('current_password'), $user->password)) {
            return $this->errorResponse(
                message: 'The provided current password is incorrect.',
                errors: ['current_password' => ['The provided current password is incorrect.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $user->update(['password' => $request->validated('password')]);

        return $this->successResponse(message: 'Password changed successfully.');
    }

    public function forgotPassword(ForgotPasswordRequest $request, PasswordResetService $resetService): JsonResponse
    {
        $resetService->sendResetToken($request->validated('email'));

        return $this->successResponse(
            data: ['reset_token_sent' => true],
            message: 'If an account matches that email, a password reset link has been sent.'
        );
    }

    public function resetPassword(ResetPasswordRequest $request, PasswordResetService $resetService): JsonResponse
    {
        $validated = $request->validated();
        $success = $resetService->resetPassword($validated['email'], $validated['token'], $validated['password']);

        if (! $success) {
            return $this->errorResponse(
                message: 'Invalid or expired password reset token.',
                errors: ['token' => ['The password reset token is invalid.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        return $this->successResponse(message: 'Password has been reset successfully.');
    }
}
