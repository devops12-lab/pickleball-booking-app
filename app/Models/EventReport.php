<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What a finished session or tournament came to. */
class EventReport extends Model
{
    protected $fillable = [
        'event_type',
        'event_id',
        'version',
        'data',
        'results_stamp',
        'generated_at',
        'corrected_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'data' => 'array',
            'generated_at' => 'datetime',
            'corrected_at' => 'datetime',
        ];
    }
}
