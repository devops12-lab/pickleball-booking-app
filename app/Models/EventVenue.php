<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Where an event is played when the place isn't a CourtFlex venue. */
class EventVenue extends Model
{
    protected $fillable = [
        'event_type',
        'event_id',
        'name',
        'address',
        'barangay',
        'city',
        'province',
        'country',
        'latitude',
        'longitude',
        'map_url',
        'instructions',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }
}
