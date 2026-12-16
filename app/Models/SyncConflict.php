<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncConflict extends Model
{
    public const string STATUS_OPEN = 'open';

    public const string STATUS_KEEP_SERVER = 'resolved_keep_server';

    public const string STATUS_APPLY_LOCAL = 'resolved_apply_local';

    public const string STATUS_MERGED = 'resolved_merged';

    public const string STATUS_DISMISSED = 'dismissed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'device_id',
        'tenant_id',
        'sync_operation_id',
        'entity_type',
        'entity_id',
        'reason',
        'local_version',
        'server_version',
        'local_payload',
        'server_payload',
        'status',
        'resolved_by',
        'resolved_at',
        'resolution_notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'local_version' => 'integer',
            'server_version' => 'integer',
            'local_payload' => 'array',
            'server_payload' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<SyncOperation, $this>
     */
    public function syncOperation(): BelongsTo
    {
        return $this->belongsTo(SyncOperation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
