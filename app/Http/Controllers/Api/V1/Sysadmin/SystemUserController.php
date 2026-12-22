<?php

namespace App\Http\Controllers\Api\V1\Sysadmin;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserSuspension;
use App\Support\Compat\AdminView;
use App\Support\Compat\Contract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Platform-wide user administration for the sysadmin panel: search every
 * account, inspect what someone is across roles and venues, create accounts
 * in any role, update profiles and role assignments, suspend/reactivate,
 * and soft-delete (anonymize) accounts while preserving history records.
 */
class SystemUserController extends Controller
{
    use ApiResponse;

    /** Roles the sysadmin can hand out when creating an account. */
    private const CREATABLE_ROLES = [
        'player' => 'Player',
        'owner' => 'Owner',
        'staff' => 'Staff',
        'organizer' => 'Organizer',
        'admin' => 'Admin',
        'sysadmin' => 'System Admin',
    ];

    /** Roles that need a venue (tenant) to belong to. */
    private const VENUE_ROLES = ['owner', 'staff', 'organizer'];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $role = trim((string) $request->query('role', ''));
        $status = trim((string) $request->query('status', ''));

        $query = User::query()
            ->with(['tenantUsers.role', 'tenantUsers.tenant', 'suspensions'])
            ->where(fn (Builder $row) => $row->whereNull('account_status')->orWhere('account_status', '!=', 'deleted'))
            ->when($status !== '', function (Builder $q) use ($status): void {
                // "unverified" is a state, not an account_status value: the
                // address was never verified.
                if ($status === 'unverified') {
                    $q->whereNull('email_verified_at');

                    return;
                }

                $q->where('account_status', $status);
            })
            ->when($role !== '', function (Builder $q) use ($role): void {
                // Players never receive a tenant_users row (that pivot only
                // exists for owner/staff/organizer/admin/sysadmin), so "player"
                // means "no active privileged role anywhere".
                if ($role === 'player') {
                    $q->whereDoesntHave('tenantUsers', fn (Builder $member) => $member
                        ->where('status', 'active')
                        ->whereHas('role', fn (Builder $roleRow) => $roleRow
                            ->whereIn('name', ['owner', 'staff', 'organizer', 'admin', 'sysadmin'])))
                        ->where(function (Builder $organizer) {
                            $organizer->whereNull('organizer_status')
                                ->orWhere('organizer_status', '!=', 'approved');
                        });

                    return;
                }

                $q->whereHas('tenantUsers.role', fn (Builder $sub) => $sub->where('name', $role));
            })
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(fn (Builder $sub) => $sub
                    ->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(email) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(phone) LIKE ?', ['%'.$search.'%']));
            })
            ->orderByRaw("CASE WHEN account_status = 'suspended' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->paginate($perPage);

        return $this->successResponse(
            data: [
                'items' => collect($query->items())->map(fn (User $user): array => $this->row($user))->all(),
                'pagination' => [
                    'current_page' => $query->currentPage(),
                    'last_page' => $query->lastPage(),
                    'per_page' => $query->perPage(),
                    'total' => $query->total(),
                ],
                'roles' => self::CREATABLE_ROLES,
            ],
            message: 'Users retrieved.'
        );
    }

    /**
     * Create an account in any role. Venue-scoped roles attach to the chosen
     * venue; admin & sysadmin accounts attach to the internal platform tenant.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateAccount($request);

        $role = $validated['role'];
        $venue = in_array($role, self::VENUE_ROLES, true) ? $this->resolveVenue((int) ($validated['venue_id'] ?? 0)) : null;

        if (in_array($role, self::VENUE_ROLES, true) && $venue === null) {
            return $this->validationError(['venue_id' => ['Choose the venue this person belongs to.']]);
        }

        // Player accounts need the male/female choice; other roles may set it.
        if ($role === 'player' && ($validated['gender'] ?? '') === '') {
            return $this->validationError(['gender' => ['Choose male or female.']]);
        }

        $user = DB::transaction(function () use ($validated, $role, $venue): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'gender' => ($role !== 'admin' && $role !== 'sysadmin' && ($validated['gender'] ?? '') !== '') ? $validated['gender'] : null,
                'password' => Hash::make($validated['password']),
                'account_status' => 'active',
                // Created by a sysadmin, so the address is trusted.
                'email_verified_at' => now(),
            ]);

            PlayerStatistic::firstOrCreate(
                ['user_id' => $user->id],
                ['current_rating' => 1200.00],
            );

            if ($role === 'player') {
                PlayerProfile::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'display_name' => $validated['name'],
                        'skill_level' => 'beginner',
                        'visibility' => 'public',
                        'avatar_style' => $validated['gender'] ?? null,
                    ],
                );
            }

            if ($role !== 'player') {
                $roleModel = Role::query()->where('name', $role)->firstOrFail();

                $tenant = $role === 'admin' || $role === 'sysadmin'
                    ? Tenant::query()->where('slug', 'platform-admin')->firstOrFail()
                    : $venue;

                TenantUser::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'user_id' => $user->id],
                    [
                        'role_id' => $roleModel->id,
                        'staff_role' => $role === 'staff' ? 'frontdesk' : null,
                        'status' => 'active',
                    ],
                );
            }

            if ($role === 'organizer') {
                $user->forceFill([
                    'organizer_status' => 'approved',
                    'organizer_approved_at' => now(),
                ])->save();
            }

            AdminView::writeAudit(
                action: 'user.created',
                summary: "Created {$user->name}'s account as ".self::CREATABLE_ROLES[$role],
                type: 'user',
                id: (int) $user->id,
                name: (string) $user->name,
                tenantId: $venue?->id,
            );

            return $user;
        });

        return $this->successResponse(
            data: $this->row($user->fresh(['tenantUsers.role', 'tenantUsers.tenant', 'suspensions'])),
            message: 'Account created.',
            code: Response::HTTP_CREATED,
        );
    }

    public function show(User $user): JsonResponse
    {
        $user->load(['tenantUsers.role', 'tenantUsers.tenant', 'suspensions', 'playerProfile', 'authProviders']);

        return $this->successResponse(
            data: $this->detail($user),
            message: 'User retrieved.'
        );
    }

    /**
     * Update profile details, optionally rotate the password, and optionally
     * change the platform role (with venue reassignment for venue roles).
     */
    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $this->validateAccount($request, updating: $user);

        return DB::transaction(function () use ($request, $user, $validated): JsonResponse {
            $roleInput = array_key_exists('role', $validated) ? $validated['role'] : null;

            if ($roleInput !== null) {
                if ((int) $user->id === (int) $request->user()->id) {
                    return $this->validationError(['role' => ["You can't change your own role."]]);
                }

                if ($user->isSysadmin() && $roleInput !== 'sysadmin') {
                    return $this->validationError(['role' => ["System Admin roles can't be changed here."]]);
                }
            }

            $venue = null;

            if ($roleInput !== null && in_array($roleInput, self::VENUE_ROLES, true)) {
                $venue = $this->resolveVenue((int) ($validated['venue_id'] ?? 0));

                if ($venue === null) {
                    return $this->validationError(['venue_id' => ['Choose the venue this person belongs to.']]);
                }
            }

            $updates = [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
            ];

            if (isset($validated['password']) && $validated['password'] !== '') {
                $updates['password'] = Hash::make($validated['password']);
            }

            // Gender may be corrected but never cleared, and platform admins
            // (admin/sysadmin, current or newly assigned) never carry one.
            if (array_key_exists('gender', $validated)) {
                $isTargetPlatformAdmin = $roleInput === 'admin'
                    || $roleInput === 'sysadmin'
                    || $user->isAdmin()
                    || $user->isSysadmin();

                if ($isTargetPlatformAdmin) {
                    $updates['gender'] = null;
                } elseif (($validated['gender'] ?? '') !== '') {
                    $updates['gender'] = $validated['gender'];
                }
            }

            if ($roleInput !== null) {
                // Deactivate prior tenant roles before applying the new role.
                TenantUser::query()
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->update(['status' => 'inactive']);

                if ($roleInput === 'organizer') {
                    $updates['organizer_status'] = 'approved';
                    $updates['organizer_approved_at'] = $user->organizer_approved_at ?? now();
                } elseif ($user->organizer_status === 'approved') {
                    $updates['organizer_status'] = null;
                    $updates['organizer_approved_at'] = null;
                }
            }

            $user->forceFill($updates)->save();

            // Keep the illustrated default avatar aligned with the gender that
            // was just saved (or cleared for platform admins).
            Contract::syncAvatarStyle($user);

            if ($roleInput !== null && $roleInput !== 'player') {
                $roleModel = Role::query()->where('name', $roleInput)->firstOrFail();

                $tenant = $roleInput === 'admin' || $roleInput === 'sysadmin'
                    ? Tenant::query()->where('slug', 'platform-admin')->firstOrFail()
                    : $venue;

                TenantUser::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'user_id' => $user->id],
                    [
                        'role_id' => $roleModel->id,
                        'staff_role' => $roleInput === 'staff' ? 'frontdesk' : null,
                        'status' => 'active',
                    ],
                );
            }

            AdminView::writeAudit(
                action: 'user.updated',
                summary: $roleInput !== null
                    ? "Updated {$user->name}'s account details (role: ".self::CREATABLE_ROLES[$roleInput].')'
                    : "Updated {$user->name}'s account details",
                type: 'user',
                id: (int) $user->id,
                name: (string) $user->name,
                tenantId: $venue?->id,
            );

            return $this->successResponse(
                data: $this->row($user->fresh(['tenantUsers.role', 'tenantUsers.tenant', 'suspensions'])),
                message: 'Account updated.',
            );
        });
    }

    /**
     * Suspend or reactivate an account. Suspension ends open sessions and
     * API tokens and blocks sign-in.
     */
    public function updateStatus(Request $request, User $user): JsonResponse
    {
        $status = (string) $request->input('status', '');
        $reason = trim((string) $request->input('reason', ''));

        if (! in_array($status, ['suspended', 'active'], true)) {
            return $this->validationError(['status' => ['Choose suspended or active.']]);
        }

        $user->loadMissing('suspensions');
        $active = $user->suspensions->first(fn (UserSuspension $row): bool => $row->lifted_at === null);

        if ($status === 'suspended') {
            if ((int) $user->id === (int) $request->user()->id) {
                return $this->errorResponse("You can't suspend your own account.", code: Response::HTTP_CONFLICT);
            }

            if ($user->isSysadmin()) {
                return $this->errorResponse("System Admin accounts can't be suspended.", code: Response::HTTP_CONFLICT);
            }

            if ($active !== null) {
                return $this->errorResponse('This account is already suspended.', code: Response::HTTP_CONFLICT);
            }

            if (mb_strlen($reason) < 10) {
                return $this->validationError(['reason' => ['Say why in a sentence (at least 10 characters). They see it when they try to sign in.']]);
            }

            DB::transaction(function () use ($user, $request, $reason): void {
                UserSuspension::create([
                    'user_id' => $user->id,
                    'suspended_by' => $request->user()->id,
                    'reason' => $reason,
                    'suspended_at' => now(),
                ]);

                $user->forceFill(['account_status' => 'suspended'])->save();

                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->tokens()->delete();

                AdminView::writeAudit(
                    action: 'user.suspended',
                    summary: "Suspended {$user->name}'s account",
                    type: 'user',
                    id: (int) $user->id,
                    name: (string) $user->name,
                    reason: $reason,
                );
            });

            return $this->successResponse(
                data: $this->row($user->fresh(['suspensions'])),
                message: 'Account suspended.'
            );
        }

        if ($active === null) {
            return $this->errorResponse("This account isn't suspended.", code: Response::HTTP_CONFLICT);
        }

        DB::transaction(function () use ($user, $request, $active, $reason): void {
            $active->update([
                'lifted_at' => now(),
                'lifted_by' => $request->user()->id,
                'lift_reason' => $reason !== '' ? $reason : null,
            ]);

            $user->forceFill(['account_status' => 'active'])->save();

            AdminView::writeAudit(
                action: 'user.reactivated',
                summary: "Reactivated {$user->name}'s account",
                type: 'user',
                id: (int) $user->id,
                name: (string) $user->name,
                reason: $reason !== '' ? $reason : null,
            );
        });

        return $this->successResponse(
            data: $this->row($user->fresh(['suspensions'])),
            message: 'Account reactivated.'
        );
    }

    /**
     * Soft-delete an account: the person can no longer sign in and leaves the
     * user list, but bookings, payments, and match history stay under an
     * anonymized identity so venue records remain intact.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->account_status === 'deleted') {
            return $this->errorResponse('This account was already deleted.', code: Response::HTTP_CONFLICT);
        }

        if ((int) $user->id === (int) $request->user()->id) {
            return $this->errorResponse("You can't delete your own account.", code: Response::HTTP_CONFLICT);
        }

        if ($user->isSysadmin()) {
            return $this->errorResponse("System Admin accounts can't be deleted.", code: Response::HTTP_CONFLICT);
        }

        $name = (string) $user->name;

        DB::transaction(function () use ($user, $name): void {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();

            $user->forceFill([
                'name' => 'Deleted account',
                'email' => 'deleted-'.$user->id.'@courtflex.invalid',
                'phone' => null,
                'avatar' => null,
                'google_id' => null,
                'mfa_enabled' => false,
                'mfa_secret' => null,
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(64)),
                'account_status' => 'deleted',
            ])->save();

            TenantUser::query()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->update(['status' => 'inactive']);

            AdminView::writeAudit(
                action: 'user.deleted',
                summary: "Deleted {$name}'s account",
                type: 'user',
                id: (int) $user->id,
                name: $name,
            );
        });

        return $this->successResponse(
            data: ['deleted' => true],
            message: "{$name}'s account was deleted."
        );
    }

    /**
     * Venue (tenant) options for role assignment — excludes the internal
     * platform tenant.
     */
    public function venues(): JsonResponse
    {
        $venues = Tenant::query()
            ->where('slug', '!=', 'platform-admin')
            ->orderBy('name')
            ->get(['id', 'name']);

        return $this->successResponse(
            data: $venues->map(fn (Tenant $tenant): array => ['id' => $tenant->id, 'name' => $tenant->name])->all(),
            message: 'Venues retrieved.'
        );
    }

    /**
     * Shared store/update validation.
     *
     * @return array<string, mixed>
     */
    private function validateAccount(Request $request, ?User $updating = null): array
    {
        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'gender' => ['sometimes', 'nullable', 'in:male,female'],
            'password' => $updating === null
                ? ['required', 'string', 'min:8', 'max:64']
                : ['sometimes', 'nullable', 'string', 'min:8', 'max:64'],
            'role' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::CREATABLE_ROLES))],
            'venue_id' => ['sometimes', 'nullable', 'integer', 'exists:tenants,id'],
        ];

        $validated = $request->validate($rules);
        $validated['email'] = mb_strtolower(trim($validated['email']));

        $emailTaken = User::query()
            ->where('email', $validated['email'])
            ->when($updating !== null, fn (Builder $q) => $q->whereKeyNot($updating->id))
            ->exists();

        if ($emailTaken) {
            throw ValidationException::withMessages([
                'email' => ['Another account already uses that email.'],
            ]);
        }

        return $validated;
    }

    private function resolveVenue(int $venueId): ?Tenant
    {
        if ($venueId <= 0) {
            return null;
        }

        /** @var Tenant|null */
        return Tenant::query()
            ->whereKey($venueId)
            ->where('slug', '!=', 'platform-admin')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(User $user): array
    {
        $activeMemberships = $user->tenantUsers->where('status', 'active')->values();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar' => $user->avatar,
            'status' => $user->account_status,
            'gender' => $user->gender,
            'auth_provider' => $user->auth_provider,
            'email_verified' => $user->email_verified_at !== null,
            'created_at' => $user->created_at?->toISOString(),
            'roles' => $activeMemberships
                ->map(fn (TenantUser $tenantUser): ?string => $tenantUser->role?->name)
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'memberships' => $activeMemberships->map(fn (TenantUser $tenantUser): array => [
                'tenant_id' => $tenantUser->tenant_id,
                'tenant_name' => $tenantUser->tenant?->name,
                'role' => $tenantUser->role?->name,
                'status' => $tenantUser->status,
            ])->all(),
            'suspended' => $user->suspensions->contains(fn (UserSuspension $row): bool => $row->lifted_at === null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(User $user): array
    {
        return [
            ...$this->row($user),
            'player_profile' => $user->playerProfile?->only(['display_name', 'skill_level', 'visibility']),
            'auth_providers' => $user->authProviders->map(fn ($provider): array => [
                'provider' => $provider->provider,
                'created_at' => $provider->created_at?->toISOString(),
            ])->all(),
            'suspensions' => $user->suspensions->map(fn (UserSuspension $row): array => [
                'reason' => $row->reason,
                'suspended_at' => $row->suspended_at?->toISOString(),
                'lifted_at' => $row->lifted_at?->toISOString(),
                'lift_reason' => $row->lift_reason,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function validationError(array $errors): JsonResponse
    {
        return $this->errorResponse(
            message: 'The given data was invalid.',
            errors: $errors,
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
