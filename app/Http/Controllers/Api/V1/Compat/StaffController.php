<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesClub;
use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\UpdateStaffCredentialsRequest;
use App\Http\Traits\ApiResponse;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\SubscriptionEntitlementService;
use App\Support\Compat\AdminView;
use App\Support\Compat\Contract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1/clubs/{club}/staff — a venue's people are its tenant users. The SPA's
 * five role keys are mapped onto this backend's role names.
 */
class StaffController extends Controller
{
    use ApiResponse, AuthorizesClub;

    public function __construct(
        protected SubscriptionEntitlementService $entitlements
    ) {}

    /** Allowed staff sub-roles under the canonical `staff` role. */
    private const STAFF_ROLES = TenantUser::STAFF_ROLES;

    public function index(Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($club)) {
            return $denied;
        }

        // Only venue staff (manager, frontdesk, scorer) belong in the staff list.
        $members = $club->tenantUsers()
            ->with(['user.playerProfile', 'user.tenantUsers', 'role'])
            ->whereHas('role', fn ($query) => $query->where('name', 'staff'))
            ->orderBy('id')
            ->get();

        return $this->successResponse(
            data: $members->map(fn (TenantUser $member) => $this->shape($member))->all()
        );
    }

    public function store(Request $request, Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($club)) {
            return $denied;
        }

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'email' => mb_strtolower(trim((string) $request->input('email', ''))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'regex:/^(?=.*[A-Za-z])(?=.*\d).*$/'],
            'staff_role' => ['sometimes', 'string', 'in:'.implode(',', self::STAFF_ROLES)],
        ], [
            'name.required' => 'Enter their full name.',
            'name.min' => 'Enter their full name.',
            'email.required' => 'Enter the email they will sign in with.',
            'email.email' => 'Enter a valid email address.',
            'email.unique' => 'This email already has a CourtFlex account.',
            'password.required' => 'Set a password they can sign in with.',
            'password.min' => 'Use at least 8 characters with a letter and a number.',
            'password.regex' => 'Use at least 8 characters with a letter and a number.',
            'staff_role.in' => 'Choose manager, frontdesk, or scorer.',
        ]);

        $staffRoleModel = Role::where('name', 'staff')->first();

        if (! $staffRoleModel) {
            return $this->errorResponse(
                'The staff role is not configured.',
                code: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $staffSubRole = $data['staff_role'] ?? 'frontdesk';

        $member = DB::transaction(function () use ($club, $data, $staffRoleModel, $staffSubRole): TenantUser {
            // Inside the transaction, so two owners' tabs can't both take the last seat.
            $this->entitlements->checkOrFail($club, 'staff');

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'account_status' => 'active',
                'email_verified_at' => now(),
            ]);

            return TenantUser::create([
                'tenant_id' => $club->id,
                'user_id' => $user->id,
                'role_id' => $staffRoleModel->id,
                'staff_role' => $staffSubRole,
                'status' => 'active',
            ]);
        });

        return $this->successResponse(
            data: $this->shape($member->load(['user', 'role'])),
            message: 'Staff account created.',
            code: Response::HTTP_CREATED
        );
    }

    public function update(Request $request, Tenant $club, TenantUser $membership): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($club)) {
            return $denied;
        }

        if (! $this->belongsToClub($club, $membership->tenant_id)) {
            return $this->errorResponse('Staff member not found in this club.', code: Response::HTTP_NOT_FOUND);
        }

        if ($membership->user_id === $request->user()->id) {
            return $this->errorResponse('You cannot change your own role.', code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $requestedSubRole = $request->input('staff_role', $request->input('role_key'));
        $request->merge(['staff_role' => $requestedSubRole]);

        $data = $request->validate([
            'staff_role' => ['required', 'string', 'in:'.implode(',', self::STAFF_ROLES)],
        ], [
            'staff_role.in' => 'Choose manager, frontdesk, or scorer.',
        ]);

        $staffRoleModel = Role::where('name', 'staff')->first();

        if (! $staffRoleModel) {
            return $this->errorResponse(
                'The staff role is not configured.',
                code: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $before = $membership->staff_role ?: 'frontdesk';
        $membership->update([
            'role_id' => $staffRoleModel->id,
            'staff_role' => $data['staff_role'],
        ]);
        $membership->load(['user', 'role']);
        $after = $membership->staff_role ?: 'frontdesk';

        if ($before !== $after) {
            AdminView::writeAudit(
                action: 'user.role_changed',
                summary: "Changed {$membership->user?->name}'s staff role from "
                    .$this->roleLabel($before).' to '.$this->roleLabel($after),
                type: 'user',
                id: (int) $membership->user_id,
                name: (string) ($membership->user?->name ?? ''),
                reason: null,
                tenantId: $club->id,
            );
        }

        return $this->successResponse(
            data: $this->shape($membership->load(['user', 'role'])),
            message: 'Staff role updated.'
        );
    }

    /** A new sign-in email, a new password, or both, for an account made for this job. */
    public function updateCredentials(UpdateStaffCredentialsRequest $request, Tenant $club, TenantUser $membership): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($club)) {
            return $denied;
        }

        if (! $this->belongsToClub($club, $membership->tenant_id) || $membership->role?->name !== 'staff') {
            return $this->errorResponse('Staff member not found in this club.', code: Response::HTTP_NOT_FOUND);
        }

        if (! $membership->isStaffOnlyAccount()) {
            return $this->errorResponse(TenantUser::SHARED_ACCOUNT_MESSAGE, code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $data = $request->validated();
        $user = $membership->user;
        $changed = [];

        if (isset($data['email']) && $data['email'] !== $user->email) {
            $user->email = $data['email'];
            $changed[] = 'email';
        }

        if (isset($data['password'])) {
            $user->password = Hash::make($data['password']);
            $changed[] = 'password';
        }

        if ($changed !== []) {
            DB::transaction(function () use ($user, $club, $changed): void {
                $user->save();
                $user->tokens()->delete();

                AdminView::writeAudit(
                    action: 'staff.credentials_changed',
                    summary: "Changed {$user->name}'s sign-in ".implode(' and ', $changed),
                    type: 'user',
                    id: (int) $user->id,
                    name: (string) $user->name,
                    tenantId: $club->id,
                );
            });
        }

        return $this->successResponse(
            data: $this->shape($membership->load(['user', 'role'])),
            message: $changed === [] ? 'No changes detected.' : 'Sign-in details updated.'
        );
    }

    public function destroy(Request $request, Tenant $club, TenantUser $membership): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($club)) {
            return $denied;
        }

        if (! $this->belongsToClub($club, $membership->tenant_id)) {
            return $this->errorResponse('Staff member not found in this club.', code: Response::HTTP_NOT_FOUND);
        }

        if ($membership->user_id === $request->user()->id) {
            return $this->errorResponse('You cannot remove yourself.', code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $membership->delete();

        return $this->successResponse(message: 'Staff removed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(TenantUser $member): array
    {
        $member->loadMissing('user.playerProfile');

        return [
            'membership_id' => (string) $member->id,
            'user' => [
                'id' => (string) $member->user_id,
                'name' => (string) ($member->user?->name ?? ''),
                'email' => (string) ($member->user?->email ?? ''),
                'avatar_url' => Contract::avatarUrl($member->user?->avatar),
                'avatar_style' => Contract::avatarStyle($member->user),
                'avatar_frame' => $member->user?->playerProfile?->avatar_frame,
            ],
            'role_key' => $member->role?->name ?? 'staff',
            'staff_role' => $member->staff_role ?: 'frontdesk',
            'status' => $member->status === 'invited' ? 'invited' : 'active',
            'invited_by' => null,
            'joined_at' => $member->created_at?->toIso8601String(),
            'can_update_sign_in' => $member->isStaffOnlyAccount(),
            'is_you' => request()->user()?->id === $member->user_id,
        ];
    }

    private function roleLabel(string $key): string
    {
        return match ($key) {
            'manager' => 'Manager',
            'frontdesk' => 'Frontdesk',
            'scorer' => 'Umpire / Scorer',
            default => Str::headline($key),
        };
    }
}
