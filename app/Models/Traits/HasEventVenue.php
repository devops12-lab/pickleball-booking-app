<?php

namespace App\Models\Traits;

use App\Models\Court;
use App\Models\EventCourtBooking;
use App\Models\EventVenue;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** An event at a CourtFlex venue, or at a place the host describes. */
trait HasEventVenue
{
    protected static function bootHasEventVenue(): void
    {
        static::deleted(function (self $event): void {
            $event->externalVenue()->delete();
            $event->ownCourts()->delete();
        });
    }

    public function externalVenue(): HasOne
    {
        return $this->hasOne(EventVenue::class, 'event_id')->where('event_type', EventCourtBooking::typeOf($this));
    }

    /** Courts that exist only for this event. */
    public function ownCourts(): HasMany
    {
        return $this->hasMany(Court::class, 'event_id')->where('event_type', EventCourtBooking::typeOf($this));
    }

    public function isExternal(): bool
    {
        return $this->venue_mode === 'external';
    }

    /** The venue hasn't agreed to the courts, so nothing is reserved. */
    public function hasOpenCourtRequest(): bool
    {
        return in_array($this->court_request_status, ['pending', 'declined'], true);
    }
}
