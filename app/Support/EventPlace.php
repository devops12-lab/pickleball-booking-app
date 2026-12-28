<?php

namespace App\Support;

use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Support\Compat\Contract;

/** Where an event is played, in one shape for CourtFlex venues and outside places. */
final class EventPlace
{
    /**
     * @return array<string, mixed>
     */
    public static function of(OpenPlaySession|Tournament $event): array
    {
        if ($event->isExternal()) {
            $place = $event->externalVenue;

            return [
                // No venue page to open.
                'id' => '',
                'slug' => '',
                'name' => (string) ($place?->name ?? 'Venue'),
                'city' => (string) ($place?->city ?? ''),
                'address' => $place?->address,
                'barangay' => $place?->barangay,
                'province' => $place?->province,
                'country' => $place?->country,
                'latitude' => $place?->latitude,
                'longitude' => $place?->longitude,
                'map_url' => $place?->map_url ?? self::mapUrl($place?->latitude, $place?->longitude),
                'external' => true,
                'instructions' => $place?->instructions,
            ];
        }

        $venue = $event instanceof Tournament ? ($event->venue ?? $event->tenant) : $event->tenant;

        return [
            'id' => (string) ($venue?->id ?? $event->tenant_id ?? ''),
            'slug' => (string) ($venue?->slug ?? ''),
            'name' => (string) ($venue?->name ?? 'Venue'),
            'city' => (string) ($venue?->venueProfile?->city ?? ''),
            ...Contract::venueLocation($venue?->venueProfile),
            'external' => false,
            'instructions' => null,
        ];
    }

    public static function name(OpenPlaySession|Tournament $event): string
    {
        return self::of($event)['name'];
    }

    private static function mapUrl(?float $latitude, ?float $longitude): ?string
    {
        return $latitude === null || $longitude === null
            ? null
            : "https://www.google.com/maps/search/?api=1&query={$latitude},{$longitude}";
    }
}
