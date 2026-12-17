<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncOperation extends Model
{
    public const string STATUS_APPLIED = 'applied';

    public const string STATUS_REJECTED = 'rejected';

    public const string STATUS_CONFLICT = 'conflict';

    public const string STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'device_id',
        'client_operation_id',
        'idempotency_key',
        'entity_type',
        'entity_id',
        'client_temp_id',
        'operation',
        'base_version',
        'payload',
        'status',
        'result_payload',
        'error_code',
        'error_message',
        'applied_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_version' => 'integer',
            'payload' => 'array',
            'result_payload' => 'array',
            'applied_at' => 'datetime',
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
