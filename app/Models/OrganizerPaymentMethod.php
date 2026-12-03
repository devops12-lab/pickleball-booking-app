<?php

namespace App\Models;

use App\Enums\TenantPaymentMethodType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment channel an organizer accepts for the open play sessions and
 * tournaments they host: cash, GCash, Maya, QRPh or a bank transfer.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property TenantPaymentMethodType $type
 * @property string|null $account_name
 * @property string|null $account_number
 * @property string|null $instructions
 * @property string|null $qr_image
 * @property bool $is_active
 * @property int $sort_order
 */
class OrganizerPaymentMethod extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'type',
        'account_name',
        'account_number',
        'instructions',
        'qr_image',
        'is_active',
        'sort_order',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'sort_order' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => TenantPaymentMethodType::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
