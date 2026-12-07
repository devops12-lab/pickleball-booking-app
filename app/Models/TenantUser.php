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
}
