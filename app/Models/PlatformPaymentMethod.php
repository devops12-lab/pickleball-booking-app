<?php

namespace App\Models;

use App\Enums\PlatformPaymentMethodType;
use Illuminate\Database\Eloquent\Model;

/**
 * A platform-level payment method managed by the system admin.
 * Owners pay subscription invoices through these channels.
 *
 * @property int $id
 * @property string $name
 * @property PlatformPaymentMethodType $type
 * @property string|null $account_name
 * @property string|null $account_number
 * @property string|null $instructions
 * @property string|null $qr_image
 * @property bool $is_active
 * @property int $sort_order
 *
 * @mixin \Eloquent
 */
class PlatformPaymentMethod extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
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
            'type' => PlatformPaymentMethodType::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
