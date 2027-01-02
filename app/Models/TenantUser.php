<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantUser extends Model
{
    use HasFactory;

    /**
     * Allowed staff sub-roles under the canonical `staff` role.
     *
     * @var list<string>
     */
    public const STAFF_ROLES = ['manager', 'frontdesk', 'scorer'];

    public const SHARED_ACCOUNT_MESSAGE = 'This person also uses their account outside your venue, so only they can change how they sign in. Ask them to use Forgot it? on the sign-in page.';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'role_id',
        'staff_role',
        'status',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Whether this account was made for this job and is used for nothing else, so the venue's
     * owner may set its sign-in details. Anyone else's account stays their own.
     */
    public function isStaffOnlyAccount(): bool
    {
        $user = $this->user;

        return $user !== null
            && $user->isPasswordAuthUser()
            && $user->organizer_status === null
            && $user->playerProfile === null
            && $user->tenantUsers->every(fn (self $row): bool => $row->id === $this->id)
            && $user->created_at !== null
            && $this->created_at !== null
            && $user->created_at->diffInMinutes($this->created_at, absolute: true) < 5;
    }
}
