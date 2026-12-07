<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailDeliveryLog extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'correlation_id',
        'message_id',
        'recipient',
        'subject',
        'provider',
        'attempt',
        'status',
        'failure_category',
        'failure_reason',
        'attempted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'attempted_at' => 'datetime',
        ];
    }
}
