<?php

namespace App\Support\Events;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What someone narrowed a list of events to, the same for open play and
 * tournaments. Everything runs in the database, so a page is always a page of
 * matching events and the count is right.
 */
final readonly class EventFilters
{
    /** Dates in filters are days in the Philippines, where the venues are. */
    public const string TIMEZONE = 'Asia/Manila';

    public const int DEFAULT_PER_PAGE = 12;

    public const int MAX_PER_PAGE = 50;

    private const float KM_PER_DEGREE = 111.195;

    public function __construct(
        public string $search,
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $until,
        public string $city,
        public ?float $latitude,
        public ?float $longitude,
        public ?float $radius,
        public ?string $price,
        public bool $hasSpots,
        public ?string $sort,
        public int $page,
        public int $perPage,
        public bool $isPaged,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'city' => ['nullable', 'string', 'max:100'],
            'lat' => ['nullable', 'required_with:lng,radius_km', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat,radius_km', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'between:1,500'],
            'price' => ['nullable', 'in:free,paid'],
            'open_spots' => ['nullable', 'in:0,1,true,false'],
            'sort' => ['nullable', 'in:soonest,newest,nearest'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'search.*' => 'Use 100 characters or fewer.',
            'date_from.*' => 'Choose a start date.',
            'date_to.after_or_equal' => 'The last day must be on or after the first day.',
            'date_to.*' => 'Choose an end date.',
            'lat.*' => "We couldn't read your location. Try again.",
            'lng.*' => "We couldn't read your location. Try again.",
            'radius_km.*' => 'Choose a distance from 1 to 500 km.',
            'price.*' => 'Choose free or paid.',
            'sort.*' => 'Choose how to sort the list.',
        ];
    }

    public static function from(Request $request): self
    {
        $day = fn (string $key): ?CarbonImmutable => $request->filled($key)
            ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query($key), self::TIMEZONE)
            : null;

        return new self(
            search: mb_strtolower(trim((string) $request->query('search', ''))),
            from: $day('date_from')?->utc(),
            until: $day('date_to')?->addDay()->utc(),
            city: mb_strtolower(trim((string) $request->query('city', ''))),
            latitude: $request->filled('lat') ? (float) $request->query('lat') : null,
            longitude: $request->filled('lng') ? (float) $request->query('lng') : null,
            radius: $request->filled('radius_km') ? (float) $request->query('radius_km') : null,
            price: $request->filled('price') ? (string) $request->query('price') : null,
            hasSpots: $request->boolean('open_spots'),
            sort: $request->filled('sort') ? (string) $request->query('sort') : null,
            page: max(1, $request->integer('page', 1)),
            perPage: $request->integer('per_page', self::DEFAULT_PER_PAGE),
            isPaged: $request->filled('page'),
        );
    }

    public function hasPoint(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    /** `%` and `_` in what someone typed are letters, not wildcards. */
    public function like(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';
    }

    /** One column against what someone typed, whatever the case. */
    public function orLike(Builder $query, string $column, string $text): void
    {
        $query->orWhereRaw("lower({$query->getQuery()->getGrammar()->wrap($column)}) like ? escape '!'", [$this->like($text)]);
    }

    public function dates(Builder $query, string $table): void
    {
        $query
            ->when($this->from !== null, fn (Builder $q): Builder => $q->where("{$table}.starts_at", '>=', $this->from))
            ->when($this->until !== null, fn (Builder $q): Builder => $q->where("{$table}.starts_at", '<', $this->until));
    }

    /**
     * City, distance and the nearest-first order. The place is the venue's, or
     * the one the host described when the event isn't at a CourtFlex venue.
     */
    public function place(Builder $query, string $table, string $eventType, string $venueColumn): void
    {
        if ($this->city === '' && ! $this->hasPoint()) {
            return;
        }

        $query
            ->leftJoin('venue_profiles as place', fn (JoinClause $join): JoinClause => $join
                ->on('place.tenant_id', '=', DB::raw($venueColumn)))
            ->leftJoin('event_venues as outside', fn (JoinClause $join): JoinClause => $join
                ->on('outside.event_id', '=', "{$table}.id")
                ->where('outside.event_type', '=', $eventType))
            ->select("{$table}.*");

        $column = fn (string $name): string => "case when {$table}.venue_mode = 'external' then outside.{$name} else place.{$name} end";

        if ($this->city !== '') {
            $query->whereRaw("lower({$column('city')}) like ? escape '!'", [$this->like($this->city)]);
        }

        if (! $this->hasPoint()) {
            return;
        }

        // Flat-earth distance squared: exact enough within the 500 km a filter
        // allows, and plain arithmetic, so it runs the same on every database.
        $north = "(({$column('latitude')}) - ?) * ".self::KM_PER_DEGREE;
        $east = "(({$column('longitude')}) - ?) * ?";
        $distance = "(({$north}) * ({$north}) + ({$east}) * ({$east}))";
        $scale = self::KM_PER_DEGREE * cos(deg2rad($this->latitude));
        $bindings = [$this->latitude, $this->latitude, $this->longitude, $scale, $this->longitude, $scale];

        if ($this->radius !== null) {
            // `+ 0` keeps it a number: SQLite receives decimals as text, which is never smaller.
            $query->whereRaw("{$distance} <= (? + 0)", [...$bindings, $this->radius ** 2]);
        }

        if ($this->sort === 'nearest') {
            $query->orderByRaw("case when ({$column('latitude')}) is null or ({$column('longitude')}) is null then 1 else 0 end")
                ->orderByRaw($distance, $bindings);
        }
    }

    public function order(Builder $query, string $table): void
    {
        if ($this->sort === 'newest' || ($this->sort === null && ! $this->isPaged)) {
            $query->orderByDesc("{$table}.created_at")->orderByDesc("{$table}.id");

            return;
        }

        $query->orderBy("{$table}.starts_at")->orderBy("{$table}.id");
    }

    /** Kilometres from the person to the event, or null when either is unknown. */
    public function distanceTo(?float $latitude, ?float $longitude): ?float
    {
        if (! $this->hasPoint() || $latitude === null || $longitude === null) {
            return null;
        }

        return self::kilometres($this->latitude, $this->longitude, $latitude, $longitude);
    }

    public static function kilometres(float $fromLatitude, float $fromLongitude, float $latitude, float $longitude): float
    {
        $dLat = deg2rad($latitude - $fromLatitude);
        $dLng = deg2rad($longitude - $fromLongitude);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($fromLatitude)) * cos(deg2rad($latitude)) * sin($dLng / 2) ** 2;

        return round(6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a)), 1);
    }
}
