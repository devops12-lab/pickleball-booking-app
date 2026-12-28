<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Auth\MfaService;
use App\Support\Compat\MePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

/**
 * A platform admin's own two-step sign-in. Turning it on or off asks for the
 * password again, so an unlocked screen isn't enough to change it.
 */
class TwoStepController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly MfaService $mfa,
        private readonly AuditLogService $auditLogs,
    ) {}

    /** A new key to add to an authenticator app. It does nothing until it's confirmed. */
    public function setup(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->mfa_enabled) {
            return $this->errorResponse('Two-step sign-in is already on.', code: Response::HTTP_CONFLICT);
        }

        if (! $this->passwordMatches($request, $user)) {
            return $this->fieldError('current_password', "That isn't your current password.");
        }

        return $this->successResponse(data: $this->mfa->begin($user));
    }

    public function confirm(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->mfa_enabled) {
            return $this->errorResponse('Two-step sign-in is already on.', code: Response::HTTP_CONFLICT);
        }

        $error = $this->mfa->confirm($user, (string) $request->string('code'));

        if ($error !== null) {
            return $this->fieldError('code', $error);
        }

        $this->auditLogs->log(action: 'auth.mfa_enabled', user: $user);

        return $this->successResponse(data: MePayload::for($user), message: 'Two-step sign-in is on.');
    }

    public function disable(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->mfa_enabled) {
            return $this->errorResponse('Two-step sign-in is already off.', code: Response::HTTP_CONFLICT);
        }

        if (! $this->passwordMatches($request, $user)) {
            return $this->fieldError('current_password', "That isn't your current password.");
        }

        $error = $this->mfa->codeError($user, (string) $request->string('code'));

        if ($error !== null) {
            return $this->fieldError('code', $error);
        }

        $this->mfa->disable($user);
        $this->auditLogs->log(action: 'auth.mfa_disabled', user: $user);

        return $this->successResponse(data: MePayload::for($user->refresh()), message: 'Two-step sign-in is off.');
    }

    private function passwordMatches(Request $request, User $user): bool
    {
        return Hash::check((string) $request->string('current_password'), $user->password);
    }

    private function fieldError(string $field, string $message): JsonResponse
    {
        return $this->errorResponse(
            message: $message,
            errors: [$field => [$message]],
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
