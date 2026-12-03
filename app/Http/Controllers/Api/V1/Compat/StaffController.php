<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesClub;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\SubscriptionEntitlementService;
use App\Support\Compat\AdminView;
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

    /** SPA role key => backend role names, in order of preference. */
    private const ROLE_CANDIDATES = [
        'owner' => ['owner'],
        'manager' => ['club_manager', 'manager'],
        'front_desk' => ['staff', 'front_desk'],
        'court_attendant' => ['staff', 'court_attendant'],
        'scorer' => ['staff', 'scorer'],
    ];

    public function index(Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($club)) {
            return $denied;
        }

        // The owner runs the venue rather than working as one of its staff.
        $members = $club->tenantUsers()
            ->with(['user', 'role'])
            ->whereHas('role', fn ($query) => $query->where('name', '!=', 'owner'))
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
        ], [
            'name.required' => 'Enter their full name.',
            'name.min' => 'Enter their full name.',
            'email.required' => 'Enter the email they will sign in with.',
            'email.email' => 'Enter a valid email address.',
            'email.unique' => 'This email already has a CourtFlex account.',
            'password.required' => 'Set a password they can sign in with.',
            'password.min' => 'Use at least 8 characters with a letter and a number.',
            'password.regex' => 'Use at least 8 characters with a letter and a number.',
        ]);

        // Staff created from the owner portal always work the front desk.
        $roleId = $this->roleIdFor('front_desk');

        if (! $roleId) {
            return $this->errorResponse(
                'The Front desk role is not configured.',
                code: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $member = DB::transaction(function () use ($club, $data, $roleId): TenantUser {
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
                'role_id' => $roleId,
                'status' => 'active',
            ]);
        });

        return $this->successResponse(
            data: $this->shape($member->load(['user', 'role'])),
            message: 'Front desk account created.',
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

        $data = $request->validate([
            'role_key' => ['required', 'in:manager,front_desk,court_attendant,scorer'],
        ]);

        $roleId = $this->roleIdFor($data['role_key']);

        if (! $roleId) {
            return $this->errorResponse(
                "No backend role matches {$data['role_key']}.",
                code: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $before = $this->roleKey($membership->role?->name);
        $membership->update(['role_id' => $roleId]);
        $membership->load(['user', 'role']);
        $after = $this->roleKey($membership->role?->name);

        if ($before !== $after) {
            AdminView::writeAudit(
                action: 'user.role_changed',
                summary: "Changed {$membership->user?->name}'s venue role from "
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
        return [
            'membership_id' => (string) $member->id,
            'user' => [
                'id' => (string) $member->user_id,
                'name' => (string) ($member->user?->name ?? ''),
                'email' => (string) ($member->user?->email ?? ''),
            ],
            'role_key' => $this->roleKey($member->role?->name),
            'status' => $member->status === 'invited' ? 'invited' : 'active',
            'invited_by' => null,
            'joined_at' => $member->created_at?->toIso8601String(),
            'is_you' => request()->user()?->id === $member->user_id,
        ];
    }

    private function denyUnlessOwner(Tenant $club): ?JsonResponse
    {
        if ($denied = $this->denyUnlessMember($club)) {
            return $denied;
        }

        $user = request()->user();

        if ($user === null
            || (! in_array('super_admin', $user->getAvailableRoles(), true) && ! $user->isOwnerOf($club))) {
            return $this->errorResponse(
                'Only the venue owner can manage staff.',
                code: Response::HTTP_FORBIDDEN
            );
        }

        return null;
    }

    private function roleKey(?string $name): string
    {
        $normalized = strtolower(trim((string) $name));

        foreach (self::ROLE_CANDIDATES as $key => $candidates) {
            if (in_array($normalized, $candidates, true)) {
                return $key;
            }
        }

        return 'manager';
    }

    private function roleLabel(string $key): string
    {
        return match ($key) {
            'manager' => 'Manager',
            'front_desk' => 'Front desk',
            'court_attendant' => 'Court attendant',
            'scorer' => 'Scorer',
            default => Str::headline($key),
        };
    }

    private function roleIdFor(string $roleKey): ?int
    {
        foreach (self::ROLE_CANDIDATES[$roleKey] ?? [] as $name) {
            $role = Role::where('name', $name)->first();

            if ($role) {
                return (int) $role->id;
            }
        }

        return null;
    }
}
