<?php

namespace App\Services;

use App\Models\Court;
use App\Models\EventCourtBooking;
use App\Models\EventVenue;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * An event at a place that isn't on CourtFlex: its address, and courts that
 * exist only for that event. No venue owns them, so they never show up in a
 * venue's courts, calendar, bookings or plan limits.
 */
class EventVenueService
{
    public const int MAX_COURTS = 20;

    /**
     * @return array{venue: array<string, mixed>, courts: list<array{id: int|null, name: string}>}|array{errors: array<string, list<string>>}
     */
    public function read(Request $request): array
    {
        $validator = Validator::make($request->only(['external_venue', 'external_courts']), [
            'external_venue' => ['required', 'array'],
            'external_venue.name' => ['required', 'string', 'min:2', 'max:120'],
            'external_venue.address' => ['required', 'string', 'min:5', 'max:255'],
            'external_venue.barangay' => ['nullable', 'string', 'max:120'],
            'external_venue.city' => ['required', 'string', 'max:120'],
            'external_venue.province' => ['nullable', 'string', 'max:120'],
            'external_venue.country' => ['nullable', 'string', 'max:80'],
            'external_venue.latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:external_venue.longitude'],
            'external_venue.longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:external_venue.latitude'],
            // Shown as a link to every visitor, so only plain web addresses.
            'external_venue.map_url' => ['nullable', 'string', 'max:500', 'url:https'],
            'external_venue.instructions' => ['nullable', 'string', 'max:1000'],
            'external_courts' => ['required', 'array', 'min:1', 'max:'.self::MAX_COURTS],
            'external_courts.*.id' => ['nullable', 'integer'],
            'external_courts.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
        ], [
            'external_venue.required' => 'Enter where the event is played.',
            'external_venue.name.*' => 'Enter the venue name.',
            'external_venue.address.*' => 'Enter the complete address.',
            'external_venue.city.*' => 'Enter the city or municipality.',
            'external_venue.map_url.*' => 'Paste a map link that starts with https://.',
            'external_venue.latitude.*' => 'Enter a valid latitude and longitude, or leave both empty.',
            'external_venue.longitude.*' => 'Enter a valid latitude and longitude, or leave both empty.',
            'external_courts.required' => 'Add at least one court.',
            'external_courts.min' => 'Add at least one court.',
            'external_courts.max' => 'Add up to '.self::MAX_COURTS.' courts.',
            'external_courts.*.name.required' => 'Name every court.',
            'external_courts.*.name.max' => 'Keep court names under 60 characters.',
            'external_courts.*.name.distinct' => 'Give each court a different name.',
        ]);

        if ($validator->fails()) {
            return ['errors' => $validator->errors()->toArray()];
        }

        $data = $validator->validated();
        $venue = array_map(fn (mixed $value): mixed => is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value, $data['external_venue']);

        return [
            'venue' => [...$venue, 'country' => $venue['country'] ?? 'Philippines'],
            'courts' => array_values(array_map(fn (array $court): array => [
                'id' => isset($court['id']) ? (int) $court['id'] : null,
                'name' => trim((string) $court['name']),
            ], $data['external_courts'])),
        ];
    }

    /**
     * Creates or renames the event's own courts. A new event has no id yet, so
     * `attach` ties them to it once it is saved.
     *
     * @param  list<array{id: int|null, name: string}>  $courts
     * @return Collection<int, Court>
     */
    public function saveCourts(array $courts, OpenPlaySession|Tournament|null $event = null): Collection
    {
        // Only this event's own courts can be renamed, whatever ids were sent.
        $own = $event === null ? collect() : $event->ownCourts()->get()->keyBy('id');

        $saved = array_map(function (array $court) use ($own): Court {
            $row = $court['id'] === null ? new Court : ($own->get($court['id']) ?? new Court);
            $row->forceFill([
                'name' => $court['name'],
                'court_type' => $row->court_type ?? 'outdoor',
                'hourly_rate' => 0,
                'is_active' => true,
            ])->save();

            return $row;
        }, $courts);

        return new Collection($saved);
    }

    /**
     * @param  Collection<int, Court>  $courts
     * @param  array<string, mixed>  $venue
     */
    public function attach(OpenPlaySession|Tournament $event, Collection $courts, array $venue): void
    {
        $type = EventCourtBooking::typeOf($event);

        // A court taken off the event may have results on it, so it's kept, unused.
        $event->ownCourts()->whereNotIn('id', $courts->modelKeys())->update(['is_active' => false]);
        Court::query()->whereKey($courts->modelKeys())->update(['event_type' => $type, 'event_id' => $event->id]);

        EventVenue::query()->updateOrCreate(
            ['event_type' => $type, 'event_id' => $event->id],
            [...array_fill_keys(['barangay', 'province', 'latitude', 'longitude', 'map_url', 'instructions'], null), ...$venue],
        );
        $event->unsetRelation('externalVenue');
    }

    /** The event moved to a CourtFlex venue. */
    public function detach(OpenPlaySession|Tournament $event): void
    {
        $event->externalVenue()->delete();
        $event->ownCourts()->update(['is_active' => false]);
        $event->unsetRelation('externalVenue');
    }
}
