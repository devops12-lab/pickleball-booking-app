<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncChangeLog extends Model
{
    public const string ACTION_UPSERT = 'upsert';

    public const string ACTION_DELETE = 'delete';

    protected $primaryKey = 'sequence';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'entity_type',
        'entity_id',
        'tenant_id',
        'user_id',
        'action',
        'version',
        'payload_snapshot',
        'origin_device_id',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'tenant_id' => 'integer',
            'user_id' => 'integer',
            'version' => 'integer',
            'payload_snapshot' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
