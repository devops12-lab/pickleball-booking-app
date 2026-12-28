<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesPlatformAdmin;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserSuspension;
use App\Services\Mail\EmailSettingsService;
use App\Support\Compat\AdminView;
use App\Support\Compat\Contract;
use App\Support\Compat\UserDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every account on CourtFlex: search by name, email or mobile, inspect what
 * someone is across the system, suspend/reactivate with a reason, and send a
 * password reset link. A suspension ends open sessions and blocks sign-in.
 */
class AdminUserController extends Controller
{
    use ApiResponse, AuthorizesPlatformAdmin;

    /** Roles an Admin can hand out when creating an account. */
    private const CREATABLE_ROLES = [
        'player' => 'Player',
        'owner' => 'Owner',
        'staff' => 'Staff',
        'organizer' => 'Organizer',
        'admin' => 'Admin',
    ];

    /** Roles that need a venue to belong to. */
    private const VENUE_ROLES = ['owner', 'staff', 'organizer'];

    public function __construct(private readonly EmailSettingsService $mail) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        // The tabbed lists page in the database. Without a tab the older
        // single list still answers, for admin apps that predate the tabs.
        if ($request->filled('tab')) {
            return $this->directory($request);
        }

        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $role = trim((string) $request->query('role', ''));
        $status = trim((string) $request->query('status', ''));
        $digits = $this->phoneDigits($q);

        $rows = User::query()
            ->where(fn ($row) => $row->whereNull('account_status')->orWhere('account_status', '!=', 'deleted'))
            ->with([
                'tenantUsers.role', 'tenantUsers.tenant', 'clubMemberships.club',
                'playerProfile', 'suspensions',
            ])
            ->get()
            ->map(fn (User $user): array => AdminView::userRow($user))
            ->filter(function (array $row) use ($q, $role, $status, $digits): bool {
                if ($role !== '' && ! in_array($role, $row['roles'], true)) {
                    return false;
                }

                if ($status !== '' && $row['status'] !== $status) {
                    return false;
                }

                if ($q === '') {
                    return true;
                }

                if (str_contains(mb_strtolower($row['name']), $q) || str_contains($row['email'], $q)) {
                    return true;
                }

                return $digits !== null
                    && $row['phone'] !== null
                    && str_contains($this->phoneDigits((string) $row['phone']) ?? '', $digits);
            })
            ->values()
            ->all();

        usort($rows, fn (array $a, array $b): int => (
            (int) ($b['status'] === 'suspended') - (int) ($a['status'] === 'suspended')
        ) ?: strcasecmp($a['name'], $b['name']));

        return $this->successResponse(data: $rows);
    }

    /**
     * Create an account in any role. Venue-scoped roles are granted on the
     * chosen venue; Super Admin accounts use the internal platform tenant.
     */
    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $name = trim((string) $request->input('name', ''));
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $phone = trim((string) $request->input('phone', ''));
        $gender = Contract::normalizeGender($request->input('gender'));
        $hasGenderInput = is_string($request->input('gender')) && trim((string) $request->input('gender')) !== '';
        $password = (string) $request->input('password', '');
        $role = strtolower(trim((string) $request->input('role', '')));
        $venueId = filter_var($request->input('venue_id'), FILTER_VALIDATE_INT) ?: null;

        $errors = [];

        // Player accounts need the male/female choice; other non-admin roles may
        // set it, and admin accounts are exempt entirely.
        if ($role === 'player' && $gender === null) {
            $errors['gender'][] = 'Choose male or female.';
        } elseif ($role !== 'admin' && $hasGenderInput && $gender === null) {
            $errors['gender'][] = 'Choose male, female, or leave it blank.';
        }

        if (mb_strlen($name) < 2) {
            $errors['name'][] = 'Enter their full name.';
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'][] = 'Enter a valid email address.';
        } elseif (User::query()->where('email', $email)->exists()) {
            $errors['email'][] = 'This email already has a CourtFlex account.';
        }

        if ($phone !== '' && preg_match('/\d{4,}/', preg_replace('/\D/', '', $phone) ?? '') !== 1) {
            $errors['phone'][] = 'Enter a valid mobile number.';
        }

        if (mb_strlen($password) < 8
            || ! preg_match('/[A-Za-z]/', $password)
            || ! preg_match('/\d/', $password)) {
            $errors['password'][] = 'Use at least 8 characters with a letter and a number.';
        }

        if (! array_key_exists($role, self::CREATABLE_ROLES)) {
            $errors['role'][] = 'Choose a role.';
        }

        $venue = null;

        if (in_array($role, self::VENUE_ROLES, true)) {
            $venue = $venueId !== null
                ? Tenant::query()->whereKey($venueId)->where('slug', '!=', 'platform-admin')->first()
                : null;

            if ($venue === null) {
                $errors['venue_id'][] = 'Choose the venue this person belongs to.';
            }
        }

        if ($errors !== []) {
            return $this->validationError($errors);
        }

        $user = DB::transaction(function () use ($name, $email, $phone, $gender, $password, $role, $venue): User {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
                'gender' => ($role !== 'admin' && $gender !== null) ? $gender : null,
                'password' => Hash::make($password),
                'account_status' => 'active',
                // A Super Admin created the account, so the address is trusted.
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
                        'display_name' => $name,
                        'skill_level' => 'beginner',
                        'visibility' => 'public',
                        'avatar_style' => $gender,
                    ],
                );
            }

            $roleName = match ($role) {
                'owner' => 'owner',
                'staff' => 'staff',
                'organizer' => 'organizer',
                'admin' => 'admin',
                default => null,
            };

            if ($roleName !== null) {
                $roleModel = Role::query()->where('name', $roleName)->firstOrFail();

                $tenant = $role === 'admin'
                    ? Tenant::firstOrCreate(
                        ['slug' => 'platform-admin'],
                        ['name' => 'CourtFlex Platform System', 'business_email' => $email, 'status' => 'active'],
                    )
                    : $venue;

                TenantUser::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'user_id' => $user->id],
                    [
                        'role_id' => $roleModel->id,
                        'staff_role' => $roleName === 'staff' ? 'frontdesk' : null,
                        'status' => 'active',
                    ],
                );
            }

            AdminView::writeAudit(
                action: 'user.created',
                summary: "Created {$user->name}'s account as ".self::CREATABLE_ROLES[$role],
                type: 'user',
                id: (int) $user->id,
                name: (string) $user->name,
                reason: null,
                tenantId: $venue?->id,
            );

            return $user;
        });

        return $this->successResponse(
            data: AdminView::userRow($user),
            message: 'Account created.',
            code: Response::HTTP_CREATED,
        );
    }

    public function show(User $user): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($user->account_status === 'deleted') {
            return $this->errorResponse('This account was deleted.', code: Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(data: AdminView::userDetail($user) + ['activity' => UserDirectory::detail($user)]);
    }

    /**
     * `POST /admin/users/:user/verify`: confirm an email address the person
     * couldn't confirm themselves, for example after a typo was fixed.
     */
    public function verifyEmail(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($user->account_status === 'deleted') {
            return $this->errorResponse('This account was deleted.', code: Response::HTTP_NOT_FOUND);
        }

        if ($denied = $this->denyChangesToSystemAdmin($request, $user)) {
            return $denied;
        }

        if ($user->email_verified_at !== null) {
            return $this->errorResponse('This email address is already confirmed.', code: Response::HTTP_CONFLICT);
        }

        $reason = trim((string) $request->input('reason', ''));

        if (mb_strlen($reason) < 10) {
            return $this->validationError(['reason' => ['Say how you checked the address (at least 10 characters).']]);
        }

        $user->forceFill(['email_verified_at' => now()])->save();

        AdminView::writeAudit(
            action: 'user.email_verified',
            summary: "Confirmed {$user->name}'s email address",
            type: 'user',
            id: (int) $user->id,
            name: (string) $user->name,
            reason: $reason,
        );

        return $this->successResponse(data: AdminView::userRow($user->fresh(['suspensions'])), message: 'Email address confirmed.');
    }

    private function directory(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'tab' => ['required', 'in:'.implode(',', UserDirectory::TABS)],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,suspended,unverified'],
            'verified' => ['nullable', 'in:yes,no'],
            'registered_from' => ['nullable', 'date_format:Y-m-d'],
            'registered_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:registered_from'],
            'location' => ['nullable', 'string', 'max:100'],
            'club' => ['nullable', 'string', 'max:100'],
            'plan' => ['nullable', 'string', 'max:60'],
            'subscription_status' => ['nullable', 'in:trialing,active,past_due,grace_period,cancelled,expired,suspended'],
            'sort' => ['nullable', 'in:'.implode(',', UserDirectory::SORTS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'registered_to.after_or_equal' => 'End the range on or after its start.',
        ]);

        $rows = UserDirectory::page($filters['tab'], $filters, (int) ($filters['page'] ?? 1));

        return $this->successResponse(
            data: UserDirectory::rows($filters['tab'], $rows->getCollection()),
            meta: ['page' => $rows->currentPage(), 'pages' => $rows->lastPage(), 'total' => $rows->total(), 'per_page' => $rows->perPage()],
        );
    }

    /**
     * `PATCH /admin/users/:user` — update profile details and optionally change
     * the account's role (and venue assignment for venue-scoped roles).
     */
    public function update(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($user->account_status === 'deleted') {
            return $this->errorResponse('This account was deleted.', code: Response::HTTP_NOT_FOUND);
        }

        if ($denied = $this->denyChangesToSystemAdmin($request, $user)) {
            return $denied;
        }

        $name = trim((string) $request->input('name', $user->name));
        $email = mb_strtolower(trim((string) $request->input('email', $user->email)));
        $phone = trim((string) $request->input('phone', (string) $user->phone));
        $hasRole = $request->has('role') && trim((string) $request->input('role', '')) !== '';
        $role = $hasRole ? strtolower(trim((string) $request->input('role', ''))) : null;
        $isTargetPlatformAdmin = $role === 'admin' || ($role === null && ($user->isAdmin() || $user->isSysadmin())) || $user->isSysadmin();
        $hasGender = ! $isTargetPlatformAdmin && $request->exists('gender');
        $gender = Contract::normalizeGender($request->input('gender'));
        $currentGender = Contract::normalizeGender($user->gender);
        $venueId = filter_var($request->input('venue_id'), FILTER_VALIDATE_INT) ?: null;
        $errors = [];

        // Gender may be corrected but never cleared, and a switch to the player
        // role needs one when the account doesn't have it yet.
        if ($hasGender && $gender === null) {
            $errors['gender'][] = 'Choose male or female.';
        } elseif ($role === 'player' && $currentGender === null && ! $hasGender) {
            $errors['gender'][] = 'Choose male or female.';
        }

        if (mb_strlen($name) < 2) {
            $errors['name'][] = 'Enter their full name.';
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'][] = 'Enter a valid email address.';
        } elseif (User::query()->where('email', $email)->whereKeyNot($user->id)->exists()) {
            $errors['email'][] = 'Another account already uses that email.';
        }

        if (mb_strlen($phone) > 50) {
            $errors['phone'][] = 'Keep the mobile number under 50 characters.';
        }

        // A new email on another admin's account would let a password reset
        // reach whoever changed it.
        if ($email !== mb_strtolower((string) $user->email)
            && $user->isAdmin()
            && (int) $user->id !== (int) $request->user()->id) {
            $errors['email'][] = "Only a System Admin can change another admin's email.";
        }

        $venue = null;

        if ($role !== null) {
            if (! array_key_exists($role, self::CREATABLE_ROLES)) {
                $errors['role'][] = 'Choose a valid role.';
            } elseif ((int) $user->id === (int) $request->user()->id) {
                $errors['role'][] = "You can't change your own role.";
            } elseif ($user->isSysadmin()) {
                $errors['role'][] = "System Admin roles can't be changed here.";
            }

            if (in_array($role, self::VENUE_ROLES, true)) {
                $venue = $venueId !== null
                    ? Tenant::query()->whereKey($venueId)->where('slug', '!=', 'platform-admin')->first()
                    : null;

                if ($venue === null) {
                    $errors['venue_id'][] = 'Choose the venue this person belongs to.';
                }
            }
        }

        if ($errors !== []) {
            return $this->validationError($errors);
        }

        DB::transaction(function () use ($user, $name, $email, $phone, $role, $venue, $isTargetPlatformAdmin, $hasGender, $gender): void {
            $updates = [
                'name' => $name,
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
            ];

            if ($isTargetPlatformAdmin) {
                $updates['gender'] = null;
            } elseif ($hasGender) {
                $updates['gender'] = $gender;
            }

            if ($role !== null) {
                // Deactivate prior tenant roles before applying the new role.
                TenantUser::query()
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->update(['status' => 'inactive']);

                if ($role === 'organizer') {
                    $updates['organizer_status'] = 'approved';
                    $updates['organizer_approved_at'] = $user->organizer_approved_at ?? now();
                } elseif ($user->organizer_status === 'approved') {
                    $updates['organizer_status'] = null;
                    $updates['organizer_approved_at'] = null;
                }
            }

            $user->forceFill($updates)->save();

            if ($role !== null) {
                if ($role === 'player') {
                    PlayerStatistic::firstOrCreate(
                        ['user_id' => $user->id],
                        ['current_rating' => 1200.00],
                    );
                    PlayerProfile::firstOrCreate(
                        ['user_id' => $user->id],
                        [
                            'display_name' => $name,
                            'skill_level' => 'beginner',
                            'visibility' => 'public',
                            'avatar_style' => $gender,
                        ],
                    );
                } else {
                    $roleModel = Role::query()->where('name', $role)->firstOrFail();

                    $tenant = $role === 'admin'
                        ? Tenant::firstOrCreate(
                            ['slug' => 'platform-admin'],
                            ['name' => 'CourtFlex Platform System', 'business_email' => $email, 'status' => 'active'],
                        )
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
            }

            // Keep the illustrated default avatar aligned with the gender that
            // was just saved (or cleared for platform admins).
            Contract::syncAvatarStyle($user);

            $summary = $role !== null
                ? "Updated {$user->name}'s account details (role: ".self::CREATABLE_ROLES[$role].')'
                : "Updated {$user->name}'s account details";

            AdminView::writeAudit(
                action: 'user.updated',
                summary: $summary,
                type: 'user',
                id: (int) $user->id,
                name: (string) $user->name,
                reason: null,
                tenantId: $venue?->id,
            );
        });

        return $this->successResponse(
            data: AdminView::userRow($user->fresh(['tenantUsers.role', 'tenantUsers.tenant', 'clubMemberships.club', 'playerProfile', 'suspensions'])),
            message: 'Account updated.',
        );
    }

    /**
     * `DELETE /admin/users/:user` — close an account for good. The person can no
     * longer sign in and leaves the user list, but bookings, payments and match
     * history stay under an anonymised name so venues keep their records.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($user->account_status === 'deleted') {
            return $this->errorResponse('This account was already deleted.', code: Response::HTTP_CONFLICT);
        }

        if ($denied = $this->denyChangesToSystemAdmin($request, $user)) {
            return $denied;
        }

        if ((int) $user->id === (int) $request->user()->id) {
            return $this->errorResponse("You can't delete your own account.", code: Response::HTTP_CONFLICT);
        }

        if ($user->isSystemAdmin()) {
            return $this->errorResponse("Super Admin accounts can't be deleted.", code: Response::HTTP_CONFLICT);
        }

        $reason = trim((string) $request->input('reason', ''));
        $name = (string) $user->name;

        DB::transaction(function () use ($user, $name, $reason): void {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();

            $user->forceFill([
                'name' => 'Deleted account',
                'email' => "deleted-{$user->id}@courtflex.invalid",
                'phone' => null,
                'avatar' => null,
                'google_id' => null,
                'mfa_enabled' => false,
                'mfa_secret' => null,
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(64)),
                'account_status' => 'deleted',
            ])->save();

            AdminView::writeAudit(
                action: 'user.deleted',
                summary: "Deleted {$name}'s account",
                type: 'user',
                id: (int) $user->id,
                name: $name,
                reason: $reason !== '' ? $reason : null,
            );
        });

        return $this->successResponse(
            data: ['deleted' => true],
            message: "{$name}'s account was deleted.",
        );
    }

    public function updateStatus(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($denied = $this->denyChangesToSystemAdmin($request, $user)) {
            return $denied;
        }

        $status = (string) $request->input('status', '');
        $reason = trim((string) $request->input('reason', ''));

        if (! in_array($status, ['suspended', 'active'], true)) {
            return $this->validationError([
                'status' => ['Choose suspended or active.'],
            ]);
        }

        $user->loadMissing('suspensions');
        $active = $user->suspensions->first(fn (UserSuspension $row): bool => $row->lifted_at === null);

        if ($status === 'suspended') {
            if ((int) $user->id === (int) $request->user()->id) {
                return $this->errorResponse("You can't suspend your own account.", code: Response::HTTP_CONFLICT);
            }

            if ($user->isSystemAdmin()) {
                return $this->errorResponse("Super Admin accounts can't be suspended.", code: Response::HTTP_CONFLICT);
            }

            if ($active !== null) {
                return $this->errorResponse('This account is already suspended.', code: Response::HTTP_CONFLICT);
            }

            if (mb_strlen($reason) < 10) {
                return $this->validationError([
                    'reason' => ['Say why in a sentence (at least 10 characters). They see it when they try to sign in.'],
                ]);
            }

            DB::transaction(function () use ($user, $request, $reason): void {
                UserSuspension::create([
                    'user_id' => $user->id,
                    'suspended_by' => $request->user()->id,
                    'reason' => $reason,
                    'suspended_at' => now(),
                ]);

                $user->forceFill(['account_status' => 'suspended'])->save();

                // The suspension ends every open session and API token.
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
        } else {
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
        }

        return $this->successResponse(
            data: AdminView::userRow($user->fresh(['suspensions'])),
            message: $status === 'suspended' ? 'Account suspended.' : 'Account reactivated.',
        );
    }

    public function sendPasswordReset(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($denied = $this->denyChangesToSystemAdmin($request, $user)) {
            return $denied;
        }

        $user->loadMissing('suspensions');
        $active = $user->suspensions->first(fn (UserSuspension $row): bool => $row->lifted_at === null);

        if ($active !== null || $user->account_status === 'suspended') {
            return $this->errorResponse(
                "Reactivate the account first. Suspended accounts can't sign in.",
                code: Response::HTTP_CONFLICT,
            );
        }

        $token = Str::random(64);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($token), 'created_at' => now()],
        );

        $this->mail->trySend(
            $user->email,
            'Reset your CourtFlex password',
            [
                'A Super Admin sent you a link to choose a new password.',
                'This link works for 30 minutes. If you did not ask for it, ignore this email.',
            ],
            $this->mail->frontendUrl("/reset-password?token={$token}"),
            'Choose a new password',
        );

        AdminView::writeAudit(
            action: 'user.password_reset_sent',
            summary: "Sent {$user->name} a password reset link",
            type: 'user',
            id: (int) $user->id,
            name: (string) $user->name,
            reason: null,
        );

        return $this->successResponse(
            data: ['sent' => true],
            message: 'Password reset link sent.',
        );
    }

    /**
     * System Admins hold the highest authority, so an Admin may look at their
     * account but never edit, reset, suspend, reactivate or delete it.
     */
    private function denyChangesToSystemAdmin(Request $request, User $user): ?JsonResponse
    {
        if (! $user->isSysadmin() || $request->user()->isSysadmin()) {
            return null;
        }

        return $this->errorResponse(
            "Only a System Admin can change a System Admin's account.",
            code: Response::HTTP_FORBIDDEN,
        );
    }

    private function phoneDigits(string $value): ?string
    {
        $digits = preg_replace('/\\D/', '', $value) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '63') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        }

        return strlen($digits) >= 4 ? $digits : null;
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
