<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Traits\HasPublicAddress;
use App\Support\PersonName;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicAddress, Notifiable;

    public const AUTH_PROVIDER_PASSWORD = 'password';

    public const AUTH_PROVIDER_GOOGLE = 'google';

    /**
     * A Google venue-owner signup that has not submitted its venue yet.
     */
    public const SIGNUP_INTENT_OWNER = 'owner';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'gender',
        'password',
        'auth_provider',
        'signup_intent',
        'google_id',
        'avatar',
        'account_status',
        'organizer_status',
        'organizer_approved_at',
        'email_verified_at',
        'mfa_enabled',
        'mfa_secret',
    ];

    /**
     * Default model attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'phone' => null,
        'gender' => null,
        'avatar' => null,
        'auth_provider' => self::AUTH_PROVIDER_PASSWORD,
        'signup_intent' => null,
        'google_id' => null,
        'email_verified_at' => null,
        'account_status' => 'active',
        'organizer_status' => null,
        'mfa_enabled' => false,
        'mfa_secret' => null,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_active_at' => 'datetime',
            'feed_seen_at' => 'datetime',
            'organizer_approved_at' => 'datetime',
            'password' => 'hashed',
            'mfa_enabled' => 'boolean',
            'mfa_secret' => 'encrypted',
        ];
    }

    /**
     * The name as people see it: every word starts with a capital. The stored text is kept as typed.
     */
    protected function name(): Attribute
    {
        return Attribute::make(get: fn (?string $value): ?string => $value === null ? null : PersonName::display($value));
    }

    /**
     * Tenant user pivots.
     */
    public function tenantUsers(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    /**
     * Tenants the user belongs to.
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_users')
            ->withPivot('role_id', 'status')
            ->withTimestamps();
    }

    /**
     * External OAuth authentication providers linked to this account.
     */
    public function authProviders(): HasMany
    {
        return $this->hasMany(UserAuthProvider::class);
    }

    /**
     * Whether this account was registered with Google Auth and must sign in via Google only.
     */
    public function isGoogleAuthUser(): bool
    {
        return ($this->auth_provider ?? self::AUTH_PROVIDER_PASSWORD) === self::AUTH_PROVIDER_GOOGLE;
    }

    /**
     * Whether this account was registered with email and password.
     */
    public function isPasswordAuthUser(): bool
    {
        return ! $this->isGoogleAuthUser();
    }

    /**
     * Get list of all available roles for this user across all contexts.
     *
     * @return list<string>
     */
    public function getAvailableRoles(): array
    {
        $tenantRoles = $this->tenantUsers()
            ->with('role')
            ->where('status', 'active')
            ->get()
            ->pluck('role.name')
            ->filter()
            ->values()
            ->all();

        $roles = $tenantRoles;

        if ($this->organizer_status === 'approved' && ! in_array('organizer', $roles, true)) {
            $roles[] = 'organizer';
        }

        if ($roles === [] && $this->isPlayerOnly()) {
            $roles[] = 'player';
        }

        return array_values(array_unique($roles));
    }

    /**
     * Direct custom user permission overrides.
     */
    public function userPermissions(): HasMany
    {
        return $this->hasMany(UserPermission::class);
    }

    /**
     * Bookings made by the user.
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * Payments made by the user.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Club memberships.
     */
    public function clubMemberships(): HasMany
    {
        return $this->hasMany(ClubMember::class);
    }

    /**
     * Payment channels this account accepts for sessions and tournaments it hosts.
     */
    public function organizerPaymentMethods(): HasMany
    {
        return $this->hasMany(OrganizerPaymentMethod::class);
    }

    /**
     * Player statistics record.
     */
    public function statistics(): HasOne
    {
        return $this->hasOne(PlayerStatistic::class);
    }

    /**
     * Global player profile; only players who set one up appear in player search.
     */
    public function playerProfile(): HasOne
    {
        return $this->hasOne(PlayerProfile::class);
    }

    /**
     * Account suspensions, including the active one and lifted history.
     */
    public function suspensions(): HasMany
    {
        return $this->hasMany(UserSuspension::class);
    }

    /**
     * Audit log entries initiated by the user.
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /**
     * Check if user account is active.
     */
    public function isActive(): bool
    {
        return $this->account_status === 'active';
    }

    /**
     * Check if user has Admin role (`admin`).
     */
    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    /**
     * Backwards-compatible alias for `isAdmin()`.
     */
    public function isSystemAdmin(): bool
    {
        return $this->isAdmin();
    }

    /**
     * Check if user has System Admin role (`sysadmin`).
     */
    public function isSysadmin(): bool
    {
        return $this->hasRole('sysadmin');
    }

    /**
     * An organizer: either approved through organizer sign-up, or holding the
     * canonical `organizer` role.
     */
    public function isOrganizer(): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        return $this->organizer_status === 'approved' || $this->hasActiveTenantRole('organizer');
    }

    /**
     * A Google venue-owner signup that has not submitted its venue yet. Until the
     * venue is submitted there is no owner membership, so the account must not be
     * treated as a player either.
     */
    public function isPendingOwnerSignup(): bool
    {
        return $this->signup_intent === self::SIGNUP_INTENT_OWNER;
    }

    /**
     * A plain player account: active, and holding no owner, staff, organizer,
     * admin, or sysadmin role anywhere.
     */
    public function isPlayerOnly(): bool
    {
        if (! $this->isActive() || $this->organizer_status === 'approved' || $this->isPendingOwnerSignup()) {
            return false;
        }

        return ! $this->tenantUsers()
            ->where('status', 'active')
            ->whereHas('role', fn ($query) => $query->whereIn('name', ['owner', 'staff', 'organizer', 'admin', 'sysadmin']))
            ->exists();
    }

    /**
     * Only organizers can start community clubs.
     */
    public function canStartClub(): bool
    {
        return $this->isOrganizer();
    }

    /**
     * The organizer sign-up applications this account sent.
     */
    public function organizerApplications(): HasMany
    {
        return $this->hasMany(OrganizerApplication::class);
    }

    /**
     * Check if user is an owner of the given tenant.
     */
    public function isOwnerOf(int|Tenant $tenant): bool
    {
        $tenantId = $tenant instanceof Tenant ? $tenant->id : $tenant;

        return $this->hasRole('owner', $tenantId);
    }

    /**
     * Check if user is a staff member of the given tenant.
     */
    public function isStaffOf(int|Tenant $tenant): bool
    {
        $tenantId = $tenant instanceof Tenant ? $tenant->id : $tenant;

        return $this->hasRole('staff', $tenantId);
    }

    /**
     * Check if user holds a specific canonical role either globally or within a specific tenant.
     */
    public function hasRole(string $roleName, ?int $tenantId = null): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        $normalized = str_replace('-', '_', strtolower($roleName));

        if ($normalized === 'player') {
            return $this->isPlayerOnly();
        }

        if (in_array($normalized, ['admin', 'sysadmin'], true)) {
            return $this->hasActiveTenantRole($normalized, null);
        }

        if ($normalized === 'organizer') {
            if ($tenantId === null) {
                return $this->isOrganizer();
            }

            return $this->hasActiveTenantRole('organizer', $tenantId);
        }

        return $this->hasActiveTenantRole($normalized, $tenantId);
    }

    /**
     * Check if the user has an active tenant_users membership with the given role name.
     */
    protected function hasActiveTenantRole(string $roleName, ?int $tenantId = null): bool
    {
        return $this->tenantUsers()
            ->whereHas('role', function ($query) use ($roleName): void {
                $query->where('name', $roleName);
            })
            ->when($tenantId !== null, function ($query) use ($tenantId): void {
                $query->where('tenant_id', $tenantId);
            })
            ->where('status', 'active')
            ->exists();
    }

    /**
     * Return all effective permission slugs for this user.
     *
     * @return list<string>
     */
    public function getPermissions(?int $tenantId = null): array
    {
        $rolePermissions = $this->tenantUsers()
            ->where('status', 'active')
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->with('role.permissions')
            ->get()
            ->flatMap(fn (TenantUser $tu) => $tu->role?->permissions ?? collect())
            ->pluck('name');

        $granted = $this->userPermissions()
            ->where('is_revoked', false)
            ->when($tenantId !== null, fn ($query) => $query->where(function ($sub) use ($tenantId): void {
                $sub->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
            }))
            ->with('permission')
            ->get()
            ->pluck('permission.name')
            ->filter();

        $revoked = $this->userPermissions()
            ->where('is_revoked', true)
            ->when($tenantId !== null, fn ($query) => $query->where(function ($sub) use ($tenantId): void {
                $sub->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
            }))
            ->with('permission')
            ->get()
            ->pluck('permission.name')
            ->filter();

        return $rolePermissions
            ->merge($granted)
            ->unique()
            ->reject(fn (string $name): bool => $revoked->contains($name))
            ->values()
            ->all();
    }

    /**
     * Check if user has a permission in platform scope or tenant scope.
     */
    public function hasPermission(string $permissionName, ?int $tenantId = null): bool
    {
        // Check direct revoked overrides first
        $isRevoked = $this->userPermissions()
            ->where('is_revoked', true)
            ->whereHas('permission', function ($query) use ($permissionName): void {
                $query->where('name', $permissionName);
            })
            ->when($tenantId !== null, function ($query) use ($tenantId): void {
                $query->where(function ($sub) use ($tenantId): void {
                    $sub->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
                });
            })
            ->exists();

        if ($isRevoked) {
            return false;
        }

        // Check direct granted overrides
        $hasDirectGrant = $this->userPermissions()
            ->where('is_revoked', false)
            ->whereHas('permission', function ($query) use ($permissionName): void {
                $query->where('name', $permissionName);
            })
            ->when($tenantId !== null, function ($query) use ($tenantId): void {
                $query->where(function ($sub) use ($tenantId): void {
                    $sub->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
                });
            })
            ->exists();

        if ($hasDirectGrant) {
            return true;
        }

        // Check role permissions through tenant_users
        return $this->tenantUsers()
            ->where('status', 'active')
            ->when($tenantId !== null, function ($query) use ($tenantId): void {
                $query->where('tenant_id', $tenantId);
            })
            ->whereHas('role.permissions', function ($query) use ($permissionName): void {
                $query->where('name', $permissionName);
            })
            ->exists();
    }

    public static function publicSection(): string
    {
        return '/players';
    }

    public static function publicAddressColumn(): string
    {
        return 'public_id';
    }

    public function newPublicAddress(): string
    {
        return self::randomAddress('usr');
    }
}
