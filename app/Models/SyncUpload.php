<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncUpload extends Model
{
    public const string STATUS_STORED = 'stored';

    public const string STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'device_id',
        'client_upload_id',
        'idempotency_key',
        'entity_type',
        'entity_id',
        'original_name',
        'mime_type',
        'size_bytes',
        'sha256',
        'disk',
        'storage_path',
        'status',
        'error_message',
        'uploaded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'uploaded_at' => 'datetime',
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
