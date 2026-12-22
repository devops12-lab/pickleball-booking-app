<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Uploads\UploadAvatarRequest;
use App\Http\Traits\ApiResponse;
use App\Models\User;
use App\Services\FileUploadService;
use App\Support\Compat\Contract;
use App\Support\Compat\MePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in person's own account, whichever app they work in.
 *
 * Venue staff can fix their name and phone without an owner editing their
 * membership, and change their own password without asking anyone at CourtFlex.
 * The email stays as it is: it is the sign-in identity and the address other
 * people's access is tied to.
 */
class AccountController extends Controller
{
    use ApiResponse;

    public function update(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $name = trim((string) $request->input('name', ''));
        $phoneInput = $request->input('phone');
        $phone = is_string($phoneInput) ? trim($phoneInput) : '';
        $isPlatformAdmin = $user->isAdmin() || $user->isSysadmin();
        $hasGender = ! $isPlatformAdmin && $request->exists('gender');
        $gender = Contract::normalizeGender($request->input('gender'));

        $errors = [];

        if (mb_strlen($name) < 2) {
            $errors['name'][] = 'Enter your full name.';
        } elseif (mb_strlen($name) > 80) {
            $errors['name'][] = 'Keep your name under 80 characters.';
        }

        if ($phone !== '' && ! preg_match('/^[0-9+()\-\s]{7,20}$/', $phone)) {
            $errors['phone'][] = 'Use digits only, like 0917 123 4567.';
        }

        // Gender may be corrected but never cleared, and never set on a
        // platform admin account.
        if ($hasGender && $gender === null) {
            $errors['gender'][] = 'Choose male or female.';
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $user->name = $name;
        $user->phone = $phone === '' ? null : $phone;
        if ($hasGender) {
            $user->gender = $gender;
        }
        $user->save();

        if ($hasGender) {
            Contract::syncAvatarStyle($user);
        }

        return $this->successResponse(
            data: MePayload::for($user->refresh()),
            message: 'Profile updated.',
        );
    }

    /**
     * `PATCH /account/gender` — the one-time male/female choice the player app
     * requires (`needs_gender` on /me). The illustrated default avatar is
     * derived from it on the server.
     */
    public function setGender(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isAdmin() || $user->isSysadmin()) {
            return $this->errorResponse(
                message: 'Platform admin accounts do not have a gender.',
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $gender = Contract::normalizeGender($request->input('gender'));

        if ($gender === null) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['gender' => ['Choose male or female.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $user->gender = $gender;
        $user->save();
        Contract::syncAvatarStyle($user);

        return $this->successResponse(
            data: MePayload::for($user->refresh()),
            message: 'Gender saved.',
        );
    }

    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isGoogleAuthUser()) {
            return $this->errorResponse(
                message: 'Accounts registered with Google do not use a password. Manage your sign-in through Google.',
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $current = (string) $request->input('current_password', '');
        $password = (string) $request->input('password', '');
        $confirmation = (string) $request->input('password_confirmation', '');

        $errors = [];

        if (! Hash::check($current, $user->password)) {
            $errors['current_password'][] = "That isn't your current password.";
        } elseif (mb_strlen($password) < 8) {
            $errors['password'][] = 'Use at least 8 characters.';
        } elseif ($password !== $confirmation) {
            $errors['password'][] = "The two passwords don't match.";
        } elseif ($password === $current) {
            $errors['password'][] = 'Choose a password different from your current one.';
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $user->password = $password;
        $user->save();

        return $this->successResponse(message: 'Password changed.');
    }

    /**
     * Upload or replace the authenticated user's profile avatar (owner, staff, organizer, admin, player).
     */
    public function uploadAvatar(UploadAvatarRequest $request, FileUploadService $fileUploadService): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->avatar) {
            $fileUploadService->deleteFromUrl($user->avatar);
        }

        $path = $fileUploadService->upload($request->file('avatar'), 'avatars');
        $user->update(['avatar' => Contract::avatarUrl($path) ?? $fileUploadService->url($path)]);

        return $this->successResponse(
            data: MePayload::for($user->refresh()),
            message: 'Avatar uploaded successfully.',
        );
    }

    /**
     * Remove the authenticated user's profile avatar.
     */
    public function removeAvatar(Request $request, FileUploadService $fileUploadService): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->avatar) {
            $fileUploadService->deleteFromUrl($user->avatar);
            $user->update(['avatar' => null]);
        }

        return $this->successResponse(
            data: MePayload::for($user->refresh()),
            message: 'Avatar removed.',
        );
    }
}
