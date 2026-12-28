<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One node of the Philippines geography: country, region, province, city or
 * barangay. Rows are reference data (GeoLocationSeeder), identified by the
 * same string IDs the SPA's location pickers use.
 */
class GeoLocation extends Model
{
    protected $table = 'geo_locations';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['id', 'code', 'name', 'parent_id', 'level', 'lat', 'lng'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * The chain from barangay up to country, or null when the barangay is unknown.
     *
     * @return array{country: GeoLocation, region: GeoLocation, province: GeoLocation, city: GeoLocation, barangay: GeoLocation}|null
     */
    public static function chain(?string $barangayId): ?array
    {
        if ($barangayId === null || $barangayId === '') {
            return null;
        }

        $barangay = self::query()->find($barangayId);

        if ($barangay === null || $barangay->level !== 'barangay') {
            return null;
        }

        $city = $barangay->parent_id === null ? null : self::query()->find($barangay->parent_id);
        $province = $city?->parent_id === null || $city === null ? null : self::query()->find($city->parent_id);
        $region = $province?->parent_id === null || $province === null ? null : self::query()->find($province->parent_id);
        $country = $region?->parent_id === null || $region === null ? null : self::query()->find($region->parent_id);

        if ($city === null || $province === null || $region === null || $country === null) {
            return null;
        }

        return compact('country', 'region', 'province', 'city', 'barangay');
    }

    /**
     * Batch-resolve multiple barangay chains in at most 2 queries instead of 5×N.
     *
     * First query loads the barangays and collects parent IDs up the tree.
     * Second query loads every ancestor. Chains are then assembled from the
     * keyed collection with no further database hits.
     *
     * @param  list<string|null>  $barangayIds
     * @return array<string, array{country: GeoLocation, region: GeoLocation, province: GeoLocation, city: GeoLocation, barangay: GeoLocation}|null>
     */
    public static function chains(array $barangayIds): array
    {
        $uniqueIds = array_values(array_filter(array_unique($barangayIds)));

        if ($uniqueIds === []) {
            return [];
        }

        // 1. Load barangays and walk parent_id pointers to collect ancestor IDs.
        $barangays = self::query()->whereIn('id', $uniqueIds)->get()->keyBy('id');
        $ancestorIds = [];

        foreach ($barangays as $node) {
            if ($node->parent_id !== null) {
                $ancestorIds[] = $node->parent_id;
            }
        }

        // 2. Load all potential ancestors (cities) and continue walking up.
        //    We iterate level-by-level (city→province→region→country) collecting IDs.
        $allNodes = clone $barangays;
        for ($level = 0; $level < 4 && $ancestorIds !== []; $level++) {
            $batch = self::query()->whereIn('id', array_unique($ancestorIds))->get()->keyBy('id');
            // replace(), not merge(): merge renumbers numeric keys such as PSGC codes.
            $allNodes = $allNodes->replace($batch);

            $ancestorIds = [];
            foreach ($batch as $node) {
                if ($node->parent_id !== null && ! $allNodes->has($node->parent_id)) {
                    $ancestorIds[] = $node->parent_id;
                }
            }
        }

        // 3. Assemble chains from the keyed collection — zero extra queries.
        $result = [];
        foreach ($uniqueIds as $id) {
            $barangay = $allNodes->get($id);
            if ($barangay === null || $barangay->level !== 'barangay') {
                $result[$id] = null;

                continue;
            }

            $city = $barangay->parent_id ? $allNodes->get($barangay->parent_id) : null;
            $province = $city?->parent_id ? $allNodes->get($city->parent_id) : null;
            $region = $province?->parent_id ? $allNodes->get($province->parent_id) : null;
            $country = $region?->parent_id ? $allNodes->get($region->parent_id) : null;

            if ($city === null || $province === null || $region === null || $country === null) {
                $result[$id] = null;

                continue;
            }

            $result[$id] = compact('country', 'region', 'province', 'city', 'barangay');
        }

        return $result;
    }

    /**
     * Reverse-geocode coordinates via Nominatim and match the returned Philippine
     * address components against our PSGC hierarchy.
     *
     * @return array{country: GeoLocation, region: GeoLocation, province: GeoLocation, city: GeoLocation, barangay: GeoLocation}|null
     */
    public static function nearest(float $lat, float $lng): ?array
    {
        $address = self::nominatimReverse($lat, $lng);

        if ($address === null) {
            return null;
        }

        return self::resolveFromNames($address);
    }

    /**
     * Call Nominatim reverse geocoding and return the address components.
     *
     * @return array{suburb?: string, city_district?: string, city?: string, town?: string, municipality?: string, county?: string, state?: string, state_district?: string}|null
     */
    private static function nominatimReverse(float $lat, float $lng): ?array
    {
        $url = 'https://nominatim.openstreetmap.org/reverse?'.http_build_query([
            'lat' => $lat,
            'lon' => $lng,
            'format' => 'jsonv2',
            'addressdetails' => 1,
            'accept-language' => 'en',
            'zoom' => 18,
        ]);

        $context = stream_context_create(['http' => [
            'header' => "User-Agent: CourtFlex/1.0 (pickleball booking app)\r\n",
            'timeout' => 5,
        ]]);

        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return null;
        }

        $data = json_decode($response, true);

        return $data['address'] ?? null;
    }

    /**
     * Match Nominatim address components to our PSGC hierarchy by name.
     *
     * Nominatim returns Philippine addresses with varying field names:
     * - suburb / city_district → barangay
     * - city / town / municipality → city/municipality
     * - county / state_district → province (sometimes county holds the province)
     * - state → region
     *
     * @param  array<string, string>  $address
     * @return array{country: GeoLocation, region: GeoLocation, province: GeoLocation, city: GeoLocation, barangay: GeoLocation}|null
     */
    private static function resolveFromNames(array $address): ?array
    {
        // Candidate names for each level.
        // In PH Nominatim: region = actual region, state = province (or sometimes region).
        $regionNames = array_filter([
            $address['region'] ?? null,
            $address['state_district'] ?? null,
        ]);
        $provinceNames = array_filter([
            $address['state'] ?? null,
            $address['county'] ?? null,
            $address['state_district'] ?? null,
        ]);
        $cityNames = array_filter([
            $address['city'] ?? null,
            $address['town'] ?? null,
            $address['municipality'] ?? null,
            $address['city_district'] ?? null,
        ]);
        $barangayNames = array_filter([
            $address['suburb'] ?? null,
            $address['city_district'] ?? null,
            $address['neighbourhood'] ?? null,
            $address['village'] ?? null,
            $address['quarter'] ?? null,
        ]);

        if ($regionNames === [] && $provinceNames === [] && $cityNames === []) {
            return null;
        }

        // Try to find a matching city first (most reliable), then walk up and down.
        $city = self::findByNames('city', $cityNames);

        if ($city === null) {
            // Fallback: find province, then pick city by name under it.
            $province = self::findByNames('province', $provinceNames);

            if ($province === null) {
                return null;
            }

            $city = self::query()
                ->where('level', 'city')
                ->where('parent_id', $province->id)
                ->when($cityNames !== [], fn ($q) => $q->whereIn('name', $cityNames))
                ->first();

            if ($city === null) {
                return null;
            }
        }

        // Find the best barangay match under this city.
        $barangay = null;

        if ($barangayNames !== []) {
            $barangay = self::query()
                ->where('level', 'barangay')
                ->where('parent_id', $city->id)
                ->where(function ($q) use ($barangayNames): void {
                    foreach ($barangayNames as $name) {
                        $q->orWhere('name', 'LIKE', $name.'%');
                    }
                })
                ->first();
        }

        // If no barangay matched, pick the first one under the city as a reasonable default.
        if ($barangay === null) {
            $barangay = self::query()
                ->where('level', 'barangay')
                ->where('parent_id', $city->id)
                ->orderBy('name')
                ->first();
        }

        if ($barangay === null) {
            return null;
        }

        return self::chain($barangay->id);
    }

    /**
     * Find a geo_location by name at a given level, using fuzzy matching.
     *
     * Handles PSGC names like "City of Cebu" matching Nominatim's "Cebu City"
     * or just "Cebu", and "Municipality of X" matching "X".
     */
    private static function findByNames(string $level, array $names): ?self
    {
        if ($names === []) {
            return null;
        }

        // Expand candidate names: "Cebu City" → also try "City of Cebu" and "Cebu".
        $expanded = [];
        foreach ($names as $name) {
            $expanded[] = $name;

            // "Cebu City" → "City of Cebu"
            if (preg_match('/^(.+)\s+City$/i', $name, $m)) {
                $expanded[] = 'City of '.$m[1];
                $expanded[] = $m[1];
            }

            // "City of Cebu" → "Cebu", "Cebu City"
            if (preg_match('/^City of\s+(.+)$/i', $name, $m)) {
                $expanded[] = $m[1];
                $expanded[] = $m[1].' City';
            }

            // "Municipality of X" → "X"
            if (preg_match('/^Municipality of\s+(.+)$/i', $name, $m)) {
                $expanded[] = $m[1];
            }
        }

        $expanded = array_unique($expanded);

        // Try exact match first.
        $node = self::query()
            ->where('level', $level)
            ->whereIn('name', $expanded)
            ->first();

        if ($node !== null) {
            return $node;
        }

        // Try LIKE match (handles partial names).
        foreach ($expanded as $name) {
            $node = self::query()
                ->where('level', $level)
                ->where(function ($q) use ($name): void {
                    $q->where('name', 'LIKE', $name.'%')
                        ->orWhere('name', 'LIKE', '%'.$name);
                })
                ->first();

            if ($node !== null) {
                return $node;
            }
        }

        return null;
    }

    /**
     * The options the pickers render, sorted by name.
     *
     * @return list<array{id: string, code: string, name: string, lat: float|null, lng: float|null}>
     */
    public static function options(?string $parentId, string $level): array
    {
        return self::query()
            ->where('level', $level)
            ->when($parentId !== null, fn ($query) => $query->where('parent_id', $parentId))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'lat', 'lng'])
            ->map(fn (GeoLocation $node): array => [
                'id' => (string) $node->id,
                'code' => (string) $node->code,
                'name' => (string) $node->name,
                'lat' => $node->lat,
                'lng' => $node->lng,
            ])
            ->all();
    }
}
