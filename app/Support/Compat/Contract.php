<?php

namespace App\Support\Compat;

use App\Enums\SessionStatus;
use App\Enums\TenantPaymentMethodType;
use App\Models\Booking;
use App\Models\BookingReceipt;
use App\Models\Club;
use App\Models\Court;
use App\Models\GeoLocation;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OrganizerPaymentMethod;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use App\Services\FileUploadService;
use App\Services\OpenPlay\DuprService;
use App\Services\OpenPlay\HostingRules;
use App\Support\EventMoneyAccess;
use App\Support\EventPlace;
use App\Support\EventVisibility;
use App\Support\OpenPlay\GameRules;
use App\Support\OpenPlay\GroupView;
use App\Support\OpenPlay\JoinRules;
use App\Support\OpenPlay\RegistrationView;
use App\Support\OpenPlay\SessionPaymentsView;
use App\Support\OpenPlay\StartChecks;
use App\Support\PublicPlayer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One place that turns backend rows into the exact shapes the SPA validates
 * (packages/api/src/schemas.ts). Money is always a decimal string, times are
 * always "HH:MM", timestamps always carry an offset.
 */
class Contract
{
    /** What a session's summary reads. */
    private const array SESSION_RELATIONS = [
        'court', 'courts', 'host', 'tenant.venueProfile', 'tenant.subscription', 'externalVenue',
        'organizerClub', 'participants.user.playerProfile', 'feePayments.refunds', 'cohosts.playerProfile',
    ];

    public const CURRENCY = 'PHP';

    /** @var list<string> */
    public const GENDERS = ['male', 'female'];

    /** @var list<string> */
    public const CLUB_STATUSES = ['active', 'pending_review', 'suspended', 'rejected'];

    /** @var list<string> */
    public const SUBSCRIPTION_STATUSES = [
        'trialing',
        'active',
        'past_due',
        'grace_period',
        'cancelled',
        'expired',
        'suspended',
    ];

    public static function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    public static function clock(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return preg_match('/^(\d{2}:\d{2})/', (string) $value, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * When a court opens and closes on one calendar date. A close at or before
     * the open time is the midnight that ends the day, and "24:00" is that same
     * midnight written out. So a court open 00:00-24:00, or 06:00-00:00, can be
     * booked in every hour of the day without a second row.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function hoursWindow(string $date, string $opensAt, string $closesAt, string $timezone): array
    {
        $open = CarbonImmutable::parse("{$date} {$opensAt}", $timezone);
        $close = CarbonImmutable::parse("{$date} {$closesAt}", $timezone);

        if ($close->lessThanOrEqualTo($open)) {
            $close = $close->addDay();
        }

        return [$open, $close];
    }

    /**
     * The widest window across several courts for one date: the earliest
     * opening to the latest close. Close times are compared as instants, so a
     * court open 06:00-03:00 keeps the day running past midnight even when
     * another court closes at 23:00.
     *
     * @param  list<array{opens_at: string, closes_at: string}>  $spans
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function widestWindow(string $date, array $spans, string $timezone): array
    {
        $windows = array_map(
            fn (array $span): array => self::hoursWindow($date, $span['opens_at'], $span['closes_at'], $timezone),
            array_values($spans),
        );

        $open = $windows[0][0];
        $close = $windows[0][1];

        foreach ($windows as [$candidateOpen, $candidateClose]) {
            if ($candidateOpen->lessThan($open)) {
                $open = $candidateOpen;
            }

            if ($candidateClose->greaterThan($close)) {
                $close = $candidateClose;
            }
        }

        return [$open, $close];
    }

    /**
     * @return array{id: string, name: string}|null
     */
    /**
     * The player's home address as `{id, code, name}` at each level, or null
     * when no barangay is saved (or it is not in the geo table).
     *
     * @return array<string, array{id: string, code: string, name: string}>|null
     */
    public static function homeLocation(?string $barangayId): ?array
    {
        $chain = GeoLocation::chain($barangayId);

        if ($chain === null) {
            return null;
        }

        $home = [];

        foreach (['country', 'region', 'province', 'city', 'barangay'] as $level) {
            $home[$level] = [
                'id' => (string) $chain[$level]->id,
                'code' => (string) $chain[$level]->code,
                'name' => (string) $chain[$level]->name,
            ];
        }

        return $home;
    }

    /**
     * Public venue location derived from the venue profile and its geo chain —
     * nothing is copied into the session, and venue contacts stay private.
     *
     * @return array{address: ?string, barangay: ?string, province: ?string, country: ?string, latitude: ?float, longitude: ?float, map_url: ?string}
     */
    public static function venueLocation(?VenueProfile $profile): array
    {
        $empty = [
            'address' => null,
            'barangay' => null,
            'province' => null,
            'country' => null,
            'latitude' => null,
            'longitude' => null,
            'map_url' => null,
        ];

        if ($profile === null) {
            return $empty;
        }

        $latitude = $profile->latitude !== null ? (float) $profile->latitude : null;
        $longitude = $profile->longitude !== null ? (float) $profile->longitude : null;
        $chain = GeoLocation::chain($profile->barangay_id);

        $address = filled($profile->address) ? (string) $profile->address : null;
        $barangay = $chain !== null ? (string) $chain['barangay']->name : null;
        $province = filled($profile->province)
            ? (string) $profile->province
            : ($chain !== null ? (string) $chain['province']->name : null);
        $country = $chain !== null ? (string) $chain['country']->name : null;

        // Coordinates win; otherwise a readable address still opens Google Maps.
        $query = $latitude !== null && $longitude !== null
            ? $latitude.','.$longitude
            : implode(', ', array_filter([$address, $barangay, $profile->city, $province], fn ($part) => filled($part)));

        return [
            'address' => $address,
            'barangay' => $barangay,
            'province' => $province,
            'country' => $country,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'map_url' => $query !== '' ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($query) : null,
        ];
    }

    public static function person(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return ['id' => (string) $user->id, 'name' => (string) $user->name];
    }

    public static function normalizeGender(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $gender = strtolower(trim($value));

        return in_array($gender, self::GENDERS, true) ? $gender : null;
    }

    /**
     * The illustrated default avatar is derived only from the player's gender.
     * Platform admins are exempt and never get a default avatar style.
     */
    public static function avatarStyle(?User $user): ?string
    {
        if ($user === null || ! $user->exists || ($user->isActive() && isset(self::platformStaff()[(int) $user->id]))) {
            return null;
        }

        return self::normalizeGender($user->gender);
    }

    /**
     * Everyone who works for the platform, looked up once per request so a long
     * list of people doesn't ask about each one. For display only: permission
     * checks always ask the user's own roles.
     *
     * @return array<int, int>
     */
    private static function platformStaff(): array
    {
        $attributes = request()->attributes;

        // Queue workers keep one request for their whole life, so they always look again.
        if (request()->route() === null || ! $attributes->has('platform_staff')) {
            $attributes->set('platform_staff', TenantUser::query()
                ->where('status', 'active')
                ->whereHas('role', fn ($role) => $role->whereIn('name', ['admin', 'sysadmin']))
                ->pluck('user_id', 'user_id')
                ->all());
        }

        return $attributes->get('platform_staff');
    }

    /**
     * Keep the stored profile style aligned with the user's gender. Payloads
     * always derive the style, so this only keeps the database in sync.
     */
    public static function syncAvatarStyle(User $user): void
    {
        $profile = $user->playerProfile()->first();

        if ($profile === null) {
            return;
        }

        $style = self::avatarStyle($user);

        if ($profile->avatar_style !== $style) {
            $profile->forceFill(['avatar_style' => $style])->save();
        }
    }

    /**
     * The avatar photo, illustrated style and frame of a user, for any person shape.
     *
     * @return array{avatar_url: ?string, avatar_style: ?string, avatar_frame: ?string}
     */
    public static function avatarFields(?User $user): array
    {
        $profile = $user?->playerProfile;

        return [
            'avatar_url' => self::avatarUrl($user?->avatar),
            'avatar_style' => self::avatarStyle($user),
            'avatar_frame' => $profile?->avatar_frame,
        ];
    }

    /**
     * Normalize a stored user avatar into a browser-loadable URL.
     * External URLs (e.g. Google OAuth photos) pass through untouched; local
     * public-disk paths and same-app /storage/... URLs normalize to root-relative
     * /storage/... so they work behind Vite proxies, tunnels, and Docker Nginx.
     */
    public static function avatarUrl(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
            $path = (string) parse_url($trimmed, PHP_URL_PATH);
            $host = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
            $appHost = strtolower((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));

            if (str_starts_with($path, '/storage/') && in_array($host, array_filter([$appHost, 'localhost', '127.0.0.1']), true)) {
                return $path;
            }

            return $trimmed;
        }

        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return $trimmed;
        }

        if (str_starts_with($trimmed, 'storage/')) {
            return '/'.$trimmed;
        }

        if ((string) config('filesystems.upload_disk', 'public') === 'public') {
            return '/storage/'.ltrim($trimmed, '/');
        }

        return $trimmed;
    }

    /**
     * Club operating rules. Stored values win; anything unset falls back to the
     * documented default below (see FIXED.md §6).
     *
     * @return array<string, mixed>
     */
    public static function defaultSettings(): array
    {
        return [
            'allow_online_booking' => true,
            'booking_payments' => [
                'pay_at_court' => true,
                'gcash' => null,
                'maya' => null,
                'require_prepayment' => false,
            ],
            'allow_guest_booking' => false,
            'allow_walk_ins' => true,
            'allow_partial_payments' => false,
            'default_slot_minutes' => 60,
            'booking_window_days' => 30,
            'allow_player_open_play' => true,
            'require_open_play_approval' => false,
            'member_join_policy' => 'open',
            'open_play_cancellation_hours' => 12,
            'cancellation_policy' => '',
            'player_cancellation_hours' => 12,
            'payment_instructions' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function settings(?VenueProfile $profile): array
    {
        $stored = is_array($profile?->settings) ? $profile->settings : [];
        $settings = array_replace_recursive(self::defaultSettings(), $stored);
        $payments = is_array($settings['booking_payments'] ?? null) ? $settings['booking_payments'] : [];

        // Older rows can store null for these text settings. The SPA contract
        // requires strings, so an unset policy reads as an empty one.
        $settings['cancellation_policy'] = (string) ($settings['cancellation_policy'] ?? '');
        $settings['payment_instructions'] = (string) ($settings['payment_instructions'] ?? '');

        // Older rows stored wallets as {name, number}; the SPA contract uses
        // account_name and account_number. Normalise both shapes on read.
        $settings['booking_payments'] = [
            'pay_at_court' => (bool) ($payments['pay_at_court'] ?? true),
            'gcash' => self::paymentWallet($payments['gcash'] ?? null),
            'maya' => self::paymentWallet($payments['maya'] ?? null),
            'require_prepayment' => (bool) ($payments['require_prepayment'] ?? false),
        ];

        return $settings;
    }

    /**
     * @return array{account_name: string, account_number: string, qr_url: string|null}|null
     */
    private static function paymentWallet(mixed $wallet): ?array
    {
        if (! is_array($wallet)) {
            return null;
        }

        $number = trim((string) ($wallet['account_number'] ?? $wallet['number'] ?? ''));

        if ($number === '') {
            return null;
        }

        return [
            'account_name' => (string) ($wallet['account_name'] ?? $wallet['name'] ?? ''),
            'account_number' => $number,
            'qr_url' => $wallet['qr_url'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function club(Tenant $tenant): array
    {
        $profile = $tenant->venueProfile;
        $status = $profile?->status;

        if (! in_array($status, self::CLUB_STATUSES, true)) {
            $status = $tenant->status === 'active' ? 'active' : 'suspended';
        }

        $subscriptionStatus = $tenant->subscription?->status;
        if (! in_array($subscriptionStatus, self::SUBSCRIPTION_STATUSES, true)) {
            $subscriptionStatus = 'trialing';
        }

        return [
            'id' => (string) $tenant->id,
            'slug' => (string) $tenant->slug,
            'name' => (string) $tenant->name,
            'tagline' => (string) ($profile?->tagline ?? ''),
            'description' => (string) ($profile?->description ?? ''),
            'rules' => (string) ($profile?->rules ?? ''),
            'logo_url' => $tenant->logo ?: null,
            'cover_url' => $profile?->cover_url,
            'contact_phone' => (string) ($profile?->contact_phone ?: ($tenant->business_phone ?? '')),
            'contact_email' => (string) ($profile?->contact_email ?: ($tenant->business_email ?? '')),
            'address' => (string) ($profile?->address ?: ($tenant->address ?? '')),
            'city' => (string) ($profile?->city ?? ''),
            'province' => (string) ($profile?->province ?? ''),
            'timezone' => (string) ($profile?->timezone ?: 'Asia/Manila'),
            'status' => $status,
            'status_reason' => $profile?->status_reason,
            'subscription_status' => $subscriptionStatus,
            'read_only' => $status !== 'active'
                || in_array($subscriptionStatus, ['expired', 'suspended', 'cancelled'], true),
            'settings' => self::settings($profile),
        ];
    }

    /** Whether a visitor can open the venue's page: approved, set up, and paid up. */
    public static function isPublicVenue(Tenant $tenant): bool
    {
        return $tenant->venueProfile !== null && ! self::club($tenant)['read_only'];
    }

    /**
     * The photo players see for a venue on cards and the booking page: the
     * venue's own cover, or the first photo in any court's gallery while the
     * cover has not been uploaded yet. Owners upload photos per court, so a
     * venue with only court photos would otherwise show a blank card.
     */
    public static function venueCover(Tenant $tenant): ?string
    {
        $cover = trim((string) ($tenant->venueProfile?->cover_url ?? ''));

        if ($cover !== '') {
            return $cover;
        }

        $courts = $tenant->relationLoaded('courts')
            ? $tenant->courts
            : $tenant->courts()->with('images')->orderBy('id')->get();

        foreach ($courts as $court) {
            $cover = self::courtCover($court);

            if ($cover !== null) {
                return $cover;
            }
        }

        return null;
    }

    /**
     * One court's photo for a card or a court page: its first gallery image.
     */
    public static function courtCover(Court $court): ?string
    {
        $court->loadMissing('images');
        $image = $court->images->first();

        return $image === null ? null : app(FileUploadService::class)->url($image->image_path);
    }

    /**
     * @return array<string, mixed>
     */
    public static function court(Court $court): array
    {
        return [
            'id' => (string) $court->id,
            'club_id' => (string) $court->tenant_id,
            'name' => (string) $court->name,
            'court_code' => (string) ($court->court_code ?: 'C-'.$court->id),
            'indoor_outdoor' => $court->court_type === 'outdoor' ? 'outdoor' : 'indoor',
            'surface_type' => (string) ($court->surface_type ?? ''),
            'base_price' => self::money($court->hourly_rate),
            'currency' => self::CURRENCY,
            'status' => in_array($court->status, ['active', 'inactive', 'maintenance'], true)
                ? $court->status
                : ($court->is_active ? 'active' : 'inactive'),
            'images' => $court->relationLoaded('images')
                ? $court->images->map(fn ($image): array => [
                    'id' => (string) $image->id,
                    'url' => app(FileUploadService::class)->url($image->image_path),
                    'sort_order' => (int) $image->sort_order,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * A facility payment channel as the owner portal reads it.
     */
    /**
     * Court checkout, read from the venue's one list of payment methods: cash
     * at the desk, GCash and Maya. Adding or pausing a channel changes both
     * court bookings and open play/tournament fees.
     *
     * @return array{pay_at_court: bool, gcash: array<string, mixed>|null, maya: array<string, mixed>|null, require_prepayment: bool}
     */
    public static function bookingPayments(Tenant $tenant): array
    {
        $methods = $tenant->paymentMethods()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $wallet = function (string $type) use ($methods): ?array {
            $method = $methods->first(fn (TenantPaymentMethod $candidate): bool => ($candidate->type instanceof TenantPaymentMethodType
                ? $candidate->type->value
                : (string) $candidate->type) === $type);

            if ($method === null || (string) ($method->account_number ?? '') === '') {
                return null;
            }

            return [
                'account_name' => (string) ($method->account_name ?: $method->name),
                'account_number' => (string) $method->account_number,
                'qr_url' => ($method->qr_image ?? '') !== ''
                    ? app(FileUploadService::class)->url($method->qr_image)
                    : null,
            ];
        };

        return [
            'pay_at_court' => $methods->contains(fn (TenantPaymentMethod $method): bool => $method->type === TenantPaymentMethodType::Cash),
            'gcash' => $wallet('gcash'),
            'maya' => $wallet('maya'),
            'require_prepayment' => false,
        ];
    }

    /**
     * Map an organizer's channel to the same checkout shape venues use.
     *
     * @return array<string, mixed>
     */
    public static function organizerPaymentMethod(OrganizerPaymentMethod $method): array
    {
        return [
            'id' => (string) $method->id,
            'name' => (string) $method->name,
            'type' => $method->type->value,
            'type_label' => $method->type->label(),
            'account_name' => $method->account_name,
            'account_number' => $method->account_number,
            'instructions' => $method->instructions,
            'qr_image_url' => ($method->qr_image ?? '') !== ''
                ? app(FileUploadService::class)->url($method->qr_image)
                : null,
            'is_active' => (bool) $method->is_active,
            'sort_order' => (int) $method->sort_order,
        ];
    }

    /**
     * The channels players see when they join a session or register for a
     * tournament. The fee belongs to whoever runs the event, so a community or
     * personal host only ever shows their own list (cash only while it is
     * empty), and a venue's own event only shows the venue's.
     *
     * @return list<array<string, mixed>>
     */
    public static function hostPaymentChannels(?string $hostType, ?int $hostId, ?Tenant $tenant): array
    {
        if (in_array($hostType, ['community', 'personal'], true)) {
            // Player accounts take cash in person; online details need an organizer account.
            return $hostId === null
                ? []
                : OrganizerPaymentMethod::query()
                    ->where('user_id', $hostId)
                    ->when($hostType === 'personal', fn (Builder $query) => $query->whereHas('user', fn (Builder $user) => $user
                        ->where('organizer_status', 'approved')
                        ->orWhereHas('tenantUsers', fn (Builder $member) => $member
                            ->where('status', 'active')
                            ->whereHas('role', fn (Builder $role) => $role->where('name', 'organizer')))))
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get()
                    ->map(fn (OrganizerPaymentMethod $method) => self::organizerPaymentMethod($method))
                    ->values()
                    ->all();
        }

        if ($tenant === null) {
            return [];
        }

        return $tenant->paymentMethods()->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (TenantPaymentMethod $method) => self::tenantPaymentMethod($method))
            ->values()
            ->all();
    }

    /**
     * How the host takes payment. Visitors read the names, but account numbers
     * and QR codes are for people who are signed in and may pay.
     *
     * @param  list<array<string, mixed>>  $channels
     * @return list<array<string, mixed>>
     */
    public static function channelsFor(?int $viewerId, array $channels): array
    {
        return $viewerId !== null ? $channels : array_map(fn (array $channel): array => [
            ...$channel,
            'account_name' => null,
            'account_number' => null,
            'instructions' => null,
            'qr_image_url' => null,
        ], $channels);
    }

    public static function tenantPaymentMethod(TenantPaymentMethod $method): array
    {
        return [
            'id' => (string) $method->id,
            'name' => (string) $method->name,
            'type' => $method->type->value,
            'type_label' => $method->type->label(),
            'account_name' => $method->account_name,
            'account_number' => $method->account_number,
            'instructions' => $method->instructions,
            'qr_image_url' => ($method->qr_image ?? '') !== ''
                ? app(FileUploadService::class)->url($method->qr_image)
                : null,
            'is_active' => (bool) $method->is_active,
            'sort_order' => (int) $method->sort_order,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function courtDetail(Court $court): array
    {
        return [
            ...self::court($court),
            'hours' => self::hours($court),
            'price_rules' => self::priceRules($court),
        ];
    }

    /**
     * Seven rows, one per weekday. A day with no stored row gets the default
     * 06:00-22:00 opening, which is what the first save will persist.
     *
     * @return list<array<string, mixed>>
     */
    public static function hours(Court $court): array
    {
        $rows = $court->operatingHours->keyBy('day_of_week');
        $hours = [];

        for ($weekday = 0; $weekday <= 6; $weekday++) {
            $row = $rows->get($weekday);

            if (! $row) {
                $hours[] = [
                    'weekday' => $weekday,
                    'is_closed' => false,
                    'opens_at' => '06:00',
                    'closes_at' => '22:00',
                ];

                continue;
            }

            $closed = (bool) $row->is_closed;
            $hours[] = [
                'weekday' => $weekday,
                'is_closed' => $closed,
                'opens_at' => $closed ? null : self::clock($row->open_time),
                'closes_at' => $closed ? null : self::clock($row->close_time),
            ];
        }

        return $hours;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function priceRules(Court $court): array
    {
        return $court->priceRules
            ->map(fn ($rule): array => [
                'id' => (string) $rule->id,
                'court_id' => (string) $rule->court_id,
                'day_of_week' => $rule->day_of_week === null ? null : (int) $rule->day_of_week,
                'starts_at' => self::clock($rule->starts_at) ?? '00:00',
                'ends_at' => self::clock($rule->ends_at) ?? '00:00',
                'price' => self::money($rule->price),
                'currency' => self::CURRENCY,
            ])
            ->values()
            ->all();
    }

    /**
     * A plan an owner can choose, with this venue's usage beside each limit.
     *
     * @return array<string, mixed>
     */
    public static function planOption(Tenant $tenant, SubscriptionPlan $plan): array
    {
        $prices = self::planPrices($plan);

        return [
            'code' => (string) $plan->slug,
            'name' => (string) $plan->name,
            'price' => self::money($plan->price),
            'currency' => self::CURRENCY,
            'billing_interval' => $plan->billing_interval === 'yearly' ? 'year' : 'month',
            'monthly_price' => $prices['monthly'],
            'yearly_price' => $prices['yearly'],
            'entitlements' => self::entitlements($tenant, $plan),
        ];
    }

    /**
     * What a plan costs for each term. A yearly plan only has a yearly price;
     * monthly plans can be paid yearly for twelve monthly payments.
     *
     * @return array{monthly: string|null, yearly: string}
     */
    public static function planPrices(SubscriptionPlan $plan): array
    {
        $yearly = $plan->billing_interval === 'yearly'
            ? (float) $plan->price
            : (float) $plan->price * 12;

        return [
            'monthly' => $plan->billing_interval === 'yearly' ? null : self::money($plan->price),
            'yearly' => self::money($yearly),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function entitlements(Tenant $tenant, ?SubscriptionPlan $plan): array
    {
        if ($plan === null) {
            return [];
        }

        $entitlements = [
            [
                'feature_key' => 'courts',
                'label' => 'Courts',
                'limit_value' => $plan->max_courts === null ? 'unlimited' : (string) $plan->max_courts,
                'usage' => $tenant->courts()->count(),
            ],
            [
                'feature_key' => 'staff',
                'label' => 'Staff seats',
                'limit_value' => $plan->max_staff === null ? 'unlimited' : (string) $plan->max_staff,
                // The owner account is the venue itself, not one of its staff seats.
                'usage' => $tenant->tenantUsers()
                    ->where('status', 'active')
                    ->whereHas('role', fn ($q) => $q->where('name', '!=', 'owner'))
                    ->count(),
            ],
        ];

        foreach ((array) ($plan->features ?? []) as $key => $value) {
            if (is_int($key)) {
                $entitlements[] = [
                    'feature_key' => (string) $value,
                    'label' => Str::headline((string) $value),
                    'limit_value' => 'included',
                ];

                continue;
            }

            $entitlements[] = [
                'feature_key' => (string) $key,
                'label' => Str::headline((string) $key),
                'limit_value' => is_bool($value)
                    ? ($value ? 'included' : 'not_included')
                    : (string) $value,
            ];
        }

        return $entitlements;
    }

    /**
     * @return array<string, mixed>
     */
    public static function subscription(Tenant $tenant, TenantSubscription $subscription): array
    {
        $subscription->loadMissing(['plan', 'invoices']);

        $plan = $subscription->plan;
        $trialEnds = $subscription->trial_ends_at;
        $trialDaysLeft = $trialEnds ? max((int) now()->diffInDays($trialEnds, false), 0) : null;
        $prices = $plan === null ? ['monthly' => '0.00', 'yearly' => '0.00'] : self::planPrices($plan);
        $term = in_array($subscription->billing_interval, ['month', 'year'], true)
            ? $subscription->billing_interval
            : ($plan?->billing_interval === 'yearly' ? 'year' : 'month');

        $entitlements = self::entitlements($tenant, $plan);

        $status = match ((string) $subscription->status) {
            'active' => 'active',
            'past_due' => 'past_due',
            'grace_period' => 'grace_period',
            'canceled', 'cancelled' => 'cancelled',
            'expired' => 'expired',
            'suspended' => 'suspended',
            default => 'trialing',
        };

        return [
            'id' => (string) $subscription->id,
            'club_id' => (string) $tenant->id,
            'status' => $status,
            'plan' => [
                'code' => (string) ($plan?->slug ?? ''),
                'name' => (string) ($plan?->name ?? ''),
                'price' => $term === 'year' ? $prices['yearly'] : ($prices['monthly'] ?? $prices['yearly']),
                'currency' => self::CURRENCY,
                'billing_interval' => $term,
                'monthly_price' => $prices['monthly'],
                'yearly_price' => $prices['yearly'],
            ],
            'trial_starts_at' => $status === 'trialing' ? $subscription->starts_at?->toIso8601String() : null,
            'trial_ends_at' => $trialEnds?->toIso8601String(),
            'trial_days_left' => $trialDaysLeft,
            'current_period_starts_at' => $subscription->starts_at?->toIso8601String(),
            'current_period_ends_at' => $subscription->ends_at?->toIso8601String(),
            'entitlements' => $entitlements,
            'invoices' => $subscription->invoices->map(fn ($invoice): array => [
                'id' => (string) $invoice->id,
                'invoice_number' => (string) $invoice->invoice_number,
                'amount' => self::money($invoice->amount),
                'currency' => self::CURRENCY,
                'billing_interval' => in_array($invoice->billing_interval, ['month', 'year'], true)
                    ? $invoice->billing_interval
                    : 'month',
                'status' => match ((string) $invoice->status) {
                    'paid' => 'paid',
                    'pending', 'issued' => 'issued',
                    'failed', 'overdue' => 'overdue',
                    'void' => 'void',
                    'draft' => 'draft',
                    default => 'issued',
                },
                'issued_at' => $invoice->created_at->toIso8601String(),
                'due_at' => ($invoice->due_at ?? $invoice->created_at)->toIso8601String(),
                'paid_at' => $invoice->paid_at?->toIso8601String(),
                'payment_method' => $invoice->payment_method,
                'payment_reference' => $invoice->payment_reference,
                'void_reason' => $invoice->void_reason,
            ])->values()->all(),
        ];
    }

    public const BOOKING_SOURCES = ['player_app', 'guest_web', 'staff_walk_in', 'owner_created'];

    public const PAY_METHODS = ['pay_at_court', 'gcash', 'maya'];

    public static function bookingStatus(mixed $status): string
    {
        return match ((string) $status) {
            'confirmed' => 'confirmed',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            'expired' => 'expired',
            default => 'pending',
        };
    }

    /** Backend payment method => SPA PaymentMethod. */
    public static function paymentMethod(mixed $method): string
    {
        return match (strtolower((string) $method)) {
            'cash' => 'cash',
            'gcash' => 'gcash_at_venue',
            'maya' => 'maya_at_venue',
            'card' => 'card_at_venue',
            default => 'other',
        };
    }

    /** SPA PaymentMethod => backend payment method string. */
    public static function backendPaymentMethod(string $method): string
    {
        return match ($method) {
            'gcash_at_venue' => 'gcash',
            'maya_at_venue' => 'maya',
            'card_at_venue' => 'card',
            'cash' => 'cash',
            default => 'other',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function receipt(?BookingReceipt $receipt): ?array
    {
        if (! $receipt) {
            return null;
        }

        return [
            'image_url' => (string) $receipt->image_url,
            'reference_number' => (string) $receipt->reference_number,
            'submitted_at' => $receipt->created_at->toIso8601String(),
            'status' => in_array($receipt->status, ['in_review', 'approved', 'rejected'], true)
                ? $receipt->status
                : 'in_review',
            'rejection_reason' => $receipt->rejection_reason,
            'reviewed_by' => self::person($receipt->reviewer),
            'reviewed_at' => $receipt->reviewed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function booking(Booking $booking): array
    {
        $booking->loadMissing(['user', 'creator', 'payments', 'receipts.reviewer']);

        $collected = $booking->payments
            ->filter(fn (Payment $payment): bool => in_array($payment->status, ['verified', 'paid'], true))
            ->sum(fn (Payment $payment): float => (float) $payment->amount);

        $total = (float) $booking->total_amount;
        $paid = (float) $collected;

        $paymentStatus = match (true) {
            $total > 0 && $paid >= $total => 'paid',
            $paid > 0 => 'partially_paid',
            default => 'unpaid',
        };

        $source = in_array($booking->source, self::BOOKING_SOURCES, true)
            ? $booking->source
            : 'player_app';

        $payMethod = in_array($booking->payment_method, self::PAY_METHODS, true)
            ? $booking->payment_method
            : null;

        return [
            'id' => (string) $booking->id,
            'club_id' => (string) $booking->tenant_id,
            'court_id' => (string) $booking->court_id,
            // This backend has no separate reservation row; the booking is the block.
            'reservation_id' => (string) $booking->id,
            'booking_code' => (string) $booking->booking_reference,
            'source' => $source,
            'starts_at' => $booking->starts_at->toIso8601String(),
            'ends_at' => $booking->ends_at->toIso8601String(),
            'status' => self::bookingStatus($booking->status),
            'payment_status' => $paymentStatus,
            'subtotal' => self::money($total),
            // No discount is stored yet, so it is always zero.
            'discount' => '0.00',
            'total' => self::money($total),
            'amount_paid' => self::money($paid),
            'balance_due' => self::money(max($total - $paid, 0)),
            'currency' => self::CURRENCY,
            'player' => self::person($booking->user),
            'guest_name' => $booking->guest_name,
            'guest_phone' => $booking->guest_phone,
            'guest_email' => $booking->guest_email,
            'notes' => $booking->notes,
            'created_by' => self::person($booking->creator)
                ?? self::person($booking->user)
                ?? (filled($booking->guest_email)
                    ? ['id' => 'guest:'.$booking->guest_email, 'name' => trim((string) $booking->guest_name).' (guest)']
                    : ['id' => '0', 'name' => 'System']),
            'created_at' => $booking->created_at->toIso8601String(),
            'payment_method' => $payMethod,
            'hold_expires_at' => $booking->hold_expires_at?->toIso8601String(),
            'receipt' => self::receipt($booking->receipts->sortByDesc('id')->first()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function paymentRecord(Payment $payment): array
    {
        return [
            'id' => (string) $payment->id,
            'booking_id' => (string) $payment->booking_id,
            'amount' => self::money($payment->amount),
            'currency' => self::CURRENCY,
            'method' => self::paymentMethod($payment->payment_method),
            'status' => $payment->status === 'refunded' ? 'voided' : 'paid',
            'reference_number' => $payment->transaction_reference,
            'received_by' => self::person($payment->recorder ?? $payment->user) ?? ['id' => '0', 'name' => 'System'],
            'received_at' => $payment->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function adjustment(Refund $refund): array
    {
        return [
            'id' => (string) $refund->id,
            'payment_record_id' => (string) $refund->payment_id,
            'booking_id' => (string) (Payment::find($refund->payment_id)?->booking_id ?? 0),
            'amount' => self::money($refund->amount),
            'currency' => self::CURRENCY,
            'adjustment_type' => in_array($refund->adjustment_type, ['refund', 'correction'], true)
                ? $refund->adjustment_type
                : 'refund',
            'reason' => (string) $refund->reason,
            'approved_by' => self::person(User::find($refund->processed_by)) ?? ['id' => '0', 'name' => 'System'],
            'created_at' => $refund->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function openPlayStatus(OpenPlaySession|string $session): string
    {
        if ($session instanceof OpenPlaySession) {
            // The state machine reads "pending_approval" and "rejected" as other
            // states, so take the stored value and not the enum.
            $stored = (string) ($session->getAttributes()['status'] ?? 'draft');
        } else {
            $stored = (string) $session;
        }

        $status = match ($stored) {
            'scheduled', 'published' => 'published',
            'live', 'in_progress' => 'live',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            'rejected' => 'rejected',
            'pending_approval' => 'pending_approval',
            'draft' => 'published',
            'registration_open', 'check_in_open' => 'published',
            'ready', 'paused', 'completing' => 'live',
            default => 'published',
        };

        // A published session rolls into live/completed with the clock, the
        // same way the SPA's mock does, without rewriting the stored row.
        if ($session instanceof OpenPlaySession
            && $status === 'published'
            && $session->starts_at !== null
            && $session->ends_at !== null) {
            $now = now();

            if ($session->ends_at->lessThanOrEqualTo($now)) {
                return 'completed';
            }

            if ($session->starts_at->lessThanOrEqualTo($now)) {
                return 'live';
            }
        }

        return $status;
    }

    public static function skillLevel(OpenPlaySession $session): string
    {
        if (filled($session->skill_level)) {
            return (string) $session->skill_level;
        }

        $value = $session->skill_level_min ?? $session->skill_level_max;

        if ($value === null) {
            return 'all';
        }

        return match (true) {
            (float) $value < 2.0 => 'beginner',
            (float) $value < 2.5 => 'novice',
            (float) $value < 3.5 => 'intermediate',
            (float) $value < 4.5 => 'advanced',
            default => 'pro',
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function organizerRef(string $type, int $id, ?Tenant $tenant = null, ?Club $club = null, ?User $host = null): array
    {
        // An organizer without a club runs sessions under their own account.
        if ($type === 'personal') {
            $user = $host !== null && (int) $host->id === $id ? $host : User::query()->find($id);

            return [
                'type' => 'personal',
                'id' => (string) $id,
                'slug' => '',
                'name' => (string) ($user?->name ?? 'Organizer'),
                'logo_url' => null,
            ];
        }

        if ($type === 'community' && $club !== null) {
            return [
                'type' => 'community',
                'id' => (string) $club->id,
                'slug' => (string) $club->slug,
                'name' => (string) $club->name,
                'logo_url' => $club->logo ?: null,
            ];
        }

        return [
            'type' => 'venue',
            'id' => (string) ($tenant?->id ?? $id),
            'slug' => (string) ($tenant?->slug ?? ''),
            'name' => (string) ($tenant?->name ?? ''),
            'logo_url' => null,
        ];
    }

    /** Who can run a session: check-in, the queue, courts and scores. */
    public static function canManageOpenPlay(OpenPlaySession $session, ?int $viewerId, ?SessionListMemo $memo = null): bool
    {
        return self::ownsOpenPlay($session, $viewerId, $memo) || self::isCoHost($session, $viewerId);
    }

    public static function isCoHost(OpenPlaySession $session, ?int $viewerId): bool
    {
        if ($viewerId === null) {
            return false;
        }

        return $session->relationLoaded('cohosts')
            ? $session->cohosts->contains('id', $viewerId)
            : $session->cohosts()->where('users.id', $viewerId)->exists();
    }

    /**
     * Who the session belongs to: its setup, money, co-hosts and cancelling. Co-hosts
     * run it without any of these.
     */
    public static function ownsOpenPlay(OpenPlaySession $session, ?int $viewerId, ?SessionListMemo $memo = null): bool
    {
        if ($viewerId === null) {
            return false;
        }

        if ((int) $session->host_id === $viewerId) {
            return true;
        }

        $memo ??= new SessionListMemo;

        if ($session->organizer_type === 'community') {
            return $memo->once("runs-club:{$session->organizer_id}:{$viewerId}", fn (): bool => DB::table('club_members')
                ->where('club_id', $session->organizer_id)
                ->where('user_id', $viewerId)
                ->whereIn('role', ['owner', 'admin', 'manager', 'organizer'])
                ->where('status', 'active')
                ->exists());
        }

        if ($session->organizer_type === 'personal') {
            return false;
        }

        return $memo->once("runs-venue:{$session->tenant_id}:{$viewerId}", fn (): bool => DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.tenant_id', $session->tenant_id)
            ->where('tenant_users.user_id', $viewerId)
            ->where('tenant_users.status', 'active')
            ->whereIn('roles.name', ['owner', 'staff'])
            ->exists());
    }

    /**
     * Who may change, cancel or delete the session. The front desk and scorers run their
     * venue's sessions, but set up only the ones they host.
     */
    public static function setsUpOpenPlay(OpenPlaySession $session, ?int $viewerId, ?SessionListMemo $memo = null): bool
    {
        if (! self::ownsOpenPlay($session, $viewerId, $memo)) {
            return false;
        }

        if ((int) $session->host_id === $viewerId || in_array($session->organizer_type, ['community', 'personal'], true)) {
            return true;
        }

        $memo ??= new SessionListMemo;

        return $memo->once("sets-up-venue:{$session->tenant_id}:{$viewerId}", fn (): bool => EventMoneyAccess::hasVenueRole((int) $session->tenant_id, (int) $viewerId, ['manager']));
    }

    /**
     * Several sessions at once, reading what they share together.
     *
     * @param  Collection<int, OpenPlaySession>  $sessions
     * @return list<array<string, mixed>>
     */
    public static function openPlaySessions(Collection $sessions, ?int $viewerId, ?SessionListMemo $memo = null): array
    {
        $sessions->loadMissing(self::SESSION_RELATIONS);
        $memo ??= new SessionListMemo;

        return $sessions->map(fn (OpenPlaySession $session): array => self::openPlaySession($session, $viewerId, $memo))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function openPlaySession(OpenPlaySession $session, ?int $viewerId, ?SessionListMemo $memo = null): array
    {
        $session->loadMissing(self::SESSION_RELATIONS);
        $memo ??= new SessionListMemo;
        $hostId = $session->host_id === null ? null : (int) $session->host_id;

        $tenant = $session->tenant;
        $profile = $tenant?->venueProfile;
        $settings = self::settings($profile);
        $type = $session->organizer_type === 'community' || $session->organizer_type === 'personal'
            ? $session->organizer_type
            : 'venue';

        $participants = $session->participants;
        $active = $participants->filter(fn ($p) => in_array($p->status, ['registered', 'checked_in', 'completed'], true));
        $waitlisted = $participants->filter(fn ($p) => $p->status === 'waitlisted');
        $held = $waitlisted->filter(fn (OpenPlayParticipant $p): bool => $p->hasOffer());
        $checked = $participants->filter(fn ($p) => in_array($p->status, ['checked_in', 'completed'], true));
        $mine = $viewerId === null
            ? null
            : $participants->first(fn ($p) => $p->user_id !== null && (int) $p->user_id === $viewerId && $p->status !== 'cancelled');

        $hours = (int) ($settings['open_play_cancellation_hours'] ?? 12);
        $courts = $session->courts->isNotEmpty()
            ? $session->courts->map(fn (Court $court) => ['id' => (string) $court->id, 'name' => (string) $court->name])->values()->all()
            : ($session->court === null ? [] : [['id' => (string) $session->court->id, 'name' => (string) $session->court->name]]);

        return [
            'id' => (string) $session->id,
            'public_path' => $session->publicPath(),
            'organizer' => self::organizerRef($type, (int) ($session->organizer_id ?? $session->tenant_id), $tenant, $session->organizerClub, $session->host),
            'venue' => EventPlace::of($session),
            // Null when no venue has to agree to the courts.
            'court_request' => $session->court_request_status === null ? null : [
                'status' => (string) $session->court_request_status,
                'reason' => $session->court_request_reason,
            ],
            'host' => self::person($session->host)
                ?? ['id' => (string) ($session->host_id ?? 0), 'name' => 'Host'],
            // Players without an organizer account take fees in cash only.
            'cash_only' => $memo->once(
                "cash-only:{$session->organizer_type}:{$hostId}",
                fn (): bool => app(HostingRules::class)->isPlayerHost($session->organizer_type, $session->host),
            ),
            'payment_channels' => self::channelsFor($viewerId, $memo->once(
                "channels:{$session->organizer_type}:{$hostId}:{$tenant?->id}",
                fn (): array => self::hostPaymentChannels($session->organizer_type, $hostId, $tenant),
            )),
            'title' => (string) $session->title,
            'description' => (string) ($session->description ?? ''),
            'cover_url' => $session->cover_path === null ? null : app(FileUploadService::class)->url($session->cover_path),
            'co_hosts' => $session->cohosts->map(fn (User $user): array => PublicPlayer::card($user))->values()->all(),
            'session_type' => (string) ($session->session_type ?: 'open_play'),
            'skill_level' => self::skillLevel($session),
            'starts_at' => $session->starts_at->toIso8601String(),
            'ends_at' => $session->ends_at->toIso8601String(),
            'registration_deadline' => ($session->registration_deadline ?? $session->starts_at)->toIso8601String(),
            'courts' => $courts,
            'capacity' => (int) $session->max_participants,
            'min_participants' => $session->min_participants,
            'registered_count' => $active->count(),
            'waitlist_count' => $waitlisted->count(),
            // A spot being offered to someone on the waitlist isn't open to others.
            'open_spots' => max(0, (int) $session->max_participants - $active->count() - $held->count()),
            'join_rules' => JoinRules::of($session)->toArray(),
            'checked_in_count' => $checked->count(),
            'fee' => self::money($session->fee),
            'member_fee' => self::money($session->member_fee),
            'currency' => self::CURRENCY,
            'members_only' => (bool) $session->members_only,
            'access' => EventVisibility::access($session),
            'status' => self::openPlayStatus($session),
            'status_reason' => $session->status_reason,
            'court_fee' => self::money($session->court_fee),
            'court_fee_paid' => self::money(self::courtFeePaid($session)),
            'my_registration' => $mine === null ? null : [
                'id' => (string) $mine->id,
                'status' => $mine->status ?: 'registered',
                'waitlist_position' => $mine->waitlist_position,
                'fee_due' => self::money($mine->fee_due),
                'fee_status' => self::participantFeeStatus($session, $mine),
                'cancel_until' => $session->starts_at->toImmutable()->subHours($hours)->toIso8601String(),
                ...RegistrationView::own($session, $mine),
            ],
            'can_manage' => self::canManageOpenPlay($session, $viewerId, $memo),
            // Asked only while it waits, so lists stay quick.
            'can_approve' => $session->getRawOriginal('status') === 'pending_approval'
                && app(HostingRules::class)->canApprove($session, $viewerId),
            // A co-host runs the session but can't change its setup, cancel it or copy it.
            'can_edit' => self::setsUpOpenPlay($session, $viewerId, $memo),
            'play_mode' => $session->play_mode ?: 'doubles',
            'team_mode' => $session->team_mode ?: 'ad_hoc',
            // Where the session sits in the v2 lifecycle (draft → published →
            // registration_open → check_in_open → ready). Null for sessions in
            // legacy-only states (live, completed, ...).
            'lifecycle_stage' => self::lifecycleStage($session),
            // Confirmed results count toward the players' rankings.
            'is_ranked' => (bool) ($session->is_ranked ?? false),
            'dupr' => ['available' => DuprService::isAvailable(), 'enabled' => (bool) ($session->dupr_enabled ?? false)],
        ];
    }

    /**
     * The v2 lifecycle stage for a session, read from the raw status column.
     * Legacy stored values that only the v2 state machine produces map to
     * their stage; anything else (live, completed, rejected, ...) is null.
     */
    public static function lifecycleStage(OpenPlaySession $session): ?string
    {
        $raw = $session->getRawOriginal('status');

        return in_array($raw, ['draft', 'published', 'registration_open', 'check_in_open', 'ready'], true)
            ? $raw
            : null;
    }

    /**
     * The other upcoming dates of a repeating session. Drafts only show to whoever set them up.
     *
     * @return list<array{id: string, starts_at: string, draft: bool}>
     */
    private static function openPlaySeries(OpenPlaySession $session, ?int $viewerId): array
    {
        if ($session->series_id === null) {
            return [];
        }

        $ownsIt = self::ownsOpenPlay($session, $viewerId);

        return OpenPlaySession::query()
            ->where('series_id', $session->series_id)
            ->whereKeyNot($session->id)
            ->where('starts_at', '>', now())
            ->whereNotIn('status', ['cancelled', 'rejected', 'completed'])
            ->when(! $ownsIt, function (Builder $query) use ($viewerId): void {
                $query->whereNotIn('status', ['draft', 'pending_approval']);
                EventVisibility::limitSessions($query, $viewerId);
            })
            ->orderBy('starts_at')
            ->limit(26)
            ->get(['id', 'starts_at', 'status'])
            ->map(fn (OpenPlaySession $date): array => [
                'id' => (string) $date->id,
                'starts_at' => $date->starts_at->toIso8601String(),
                'draft' => $date->getRawOriginal('status') === 'draft',
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function openPlaySetup(OpenPlaySession $session): array
    {
        $rules = GameRules::for($session);

        return [
            'automation_mode' => $session->automationMode()->value,
            'match_format' => (string) ($session->match_format ?: 'fair_queue'),
            'min_qualifying_games' => $session->min_qualifying_games,
            'max_qualifying_games' => $session->max_qualifying_games,
            'max_consecutive_games' => $session->max_consecutive_games,
            'min_rest_minutes' => (int) $session->min_rest_minutes,
            'playoff_config' => $session->playoff_config,
            'target_score' => $rules['target'],
            'win_by' => $rules['win_by'],
            'score_cap' => $rules['cap'] ?? null,
            'time_limit_minutes' => $rules['time_limit_minutes'] ?? null,
        ];
    }

    /**
     * How the session is played, for the short explanation everyone reads.
     *
     * @return array<string, mixed>
     */
    private static function openPlayGame(OpenPlaySession $session): array
    {
        $rules = GameRules::for($session);
        $session->loadMissing('groups.courts');
        $hasGroups = $session->groups->isNotEmpty();
        // Skill groups each have their own bracket.
        $config = $hasGroups
            ? $session->groups->pluck('playoff_config')->first(fn ($config): bool => ! empty($config['enabled']))
            : $session->playoff_config;

        return [
            'match_format' => (string) ($session->match_format ?: 'fair_queue'),
            'target_score' => $rules['target'],
            'win_by' => $rules['win_by'],
            'time_limit_minutes' => $rules['time_limit_minutes'] ?? null,
            'max_wins' => (int) ($session->queue_config['max_consecutive_wins'] ?? 3),
            'by_level' => $hasGroups,
            'levels' => $session->groups->map(fn ($group): array => [
                'name' => $group->name,
                'courts' => $session->courts->whereIn('id', $group->courtIds())->pluck('name')->values()->all(),
            ])->values()->all(),
            'bracket' => empty($config['enabled']) ? null : [
                // Null sends everyone.
                'players' => ($config['qualify_mode'] ?? null) === 'all_checked_in' || empty($config['qualify_count'])
                    ? null
                    : (int) $config['qualify_count'],
                'straight' => ($config['entry'] ?? null) === 'straight',
                'games' => $hasGroups
                    ? $session->groups->first(fn ($group): bool => ! empty($group->playoff_config['enabled']))?->games_per_player
                    : $session->max_qualifying_games,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function openPlayDetail(OpenPlaySession $session, ?int $viewerId): array
    {
        $base = self::openPlaySession($session, $viewerId);
        $participants = $session->participants;
        $manage = $base['can_manage'];
        $handlesMoney = EventMoneyAccess::canRecord($session, $viewerId);
        $settings = self::settings($session->tenant?->venueProfile);
        $hours = (int) ($settings['open_play_cancellation_hours'] ?? 12);
        $liveSlug = EventVisibility::of($session) === 'public' && filled($session->slug) ? (string) $session->slug : null;

        $roster = $participants
            ->filter(fn ($p) => in_array($p->status, ['registered', 'checked_in', 'waitlisted'], true))
            ->sortBy(fn ($p) => [$p->waitlist_position ?? 0, $p->created_at?->getTimestamp() ?? 0])
            ->map(fn ($p) => [
                'player' => PublicPlayer::card($p->user, $manage || (int) $p->user_id === $viewerId),
                'status' => $p->status,
                'waitlist_position' => $p->waitlist_position,
                'is_guest' => $p->isGuest(),
            ])
            ->values()
            ->all();

        $placing = $manage ? GroupView::placing($session) : [];
        $details = $manage ? RegistrationView::details($session) : [];
        $list = $manage
            ? $participants
                ->sortBy(fn ($p) => $p->created_at?->getTimestamp() ?? 0)
                ->map(function ($p) use ($session, $handlesMoney, $placing, $details): array {
                    $profile = $p->user?->playerProfile?->skill_level ?? $p->event_level;
                    $pending = $session->feePayments
                        ->where('kind', 'session_fee')
                        ->where('open_play_participant_id', $p->id)
                        ->where('status', 'pending')
                        ->sortByDesc('id')
                        ->first();

                    return [
                        'id' => (string) $p->id,
                        'player' => [
                            'id' => $p->playerKey(),
                            'name' => (string) ($p->user?->name ?? 'Player'),
                            'skill_level' => $profile ?: 'intermediate',
                        ] + self::avatarFields($p->user),
                        'status' => $p->status,
                        'queue_state' => $p->queue_state,
                        'waitlist_position' => $p->waitlist_position,
                        'is_member' => (bool) $p->is_member,
                        'registered_at' => ($p->created_at ?? now())->toIso8601String(),
                        'checked_in_at' => $p->checked_in_at?->toIso8601String(),
                        'fee_due' => self::money($p->fee_due),
                        'fee_paid' => self::money(self::participantFeePaid($session, $p)),
                        'fee_status' => self::participantFeeStatus($session, $p),
                        'payment_method' => $pending?->method,
                        // A scorer runs matches but doesn't handle money.
                        'payment_reference' => $handlesMoney ? $pending?->reference_number : null,
                        'receipt_url' => $handlesMoney ? SessionPaymentsView::receiptUrl($session, $pending) : null,
                        'games_played' => (int) $p->games_played,
                    ] + ($placing[(int) $p->id] ?? []) + $details[(int) $p->id];
                })
                ->values()
                ->all()
            : [];

        $myScorerAssignments = [];
        if ($viewerId !== null) {
            $allocations = OpenPlayCourtAllocation::query()
                ->with(['court', 'currentMatch.gameMatch'])
                ->where('open_play_session_id', $session->id)
                ->where('scoring_mode', 'live_scorer')
                ->where('scorer_user_id', $viewerId)
                ->get();

            $activeMatches = OpenPlayMatch::query()
                ->with(['court', 'gameMatch'])
                ->where('open_play_session_id', $session->id)
                ->where('scoring_mode', 'live_scorer')
                ->where('scorer_user_id', $viewerId)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->orderByRaw('CASE WHEN match_id IS NOT NULL THEN 0 ELSE 1 END')
                ->latest('id')
                ->get();

            $byCourt = [];
            foreach ($allocations as $alloc) {
                $cid = (string) $alloc->court_id;
                $m = $alloc->currentMatch;
                if ($m !== null && in_array($m->status->value, ['completed', 'cancelled'], true)) {
                    $m = null;
                }
                $gameMatchId = $m?->match_id !== null ? (string) $m->match_id : null;
                $byCourt[$cid] = [
                    'court_id' => $cid,
                    'court_name' => (string) ($alloc->court?->name ?? 'Court'),
                    'open_play_match_id' => $m !== null ? (string) $m->id : null,
                    'match_status' => $m?->status?->value,
                    'game_match_id' => $gameMatchId,
                    'live_url' => match (true) {
                        $m?->gameMatch !== null => $session->matchPath($m->gameMatch),
                        $alloc->court !== null => $session->courtScorePath($alloc->court),
                        default => $session->publicPath(),
                    },
                ];
            }

            foreach ($activeMatches as $m) {
                $cid = $m->court_id !== null ? (string) $m->court_id : "match-{$m->id}";
                $gameMatchId = $m->match_id !== null ? (string) $m->match_id : null;
                if (! isset($byCourt[$cid]) || ($byCourt[$cid]['game_match_id'] === null && $gameMatchId !== null)) {
                    $byCourt[$cid] = [
                        'court_id' => $m->court_id !== null ? (string) $m->court_id : '',
                        'court_name' => (string) ($m->court?->name ?? 'Assigned court'),
                        'open_play_match_id' => (string) $m->id,
                        'match_status' => $m->status->value,
                        'game_match_id' => $gameMatchId,
                        'live_url' => match (true) {
                            $m->gameMatch !== null => $session->matchPath($m->gameMatch),
                            $m->court !== null => $session->courtScorePath($m->court),
                            default => $session->publicPath(),
                        },
                    ];
                }
            }

            $myScorerAssignments = array_values($byCourt);
        }

        return $base + [
            'can_handle_payments' => $handlesMoney,
            'can_refund_payments' => EventMoneyAccess::canRefund($session, $viewerId),
            'participants' => $list,
            'roster' => $roster,
            'cancellation_hours' => $hours,
            'live_slug' => $liveSlug,
            'my_scorer_assignments' => $myScorerAssignments,
            'skill_groups' => GroupView::setup($session, $viewerId),
            ...RegistrationView::joining($session, $viewerId),
            'my_guests' => $viewerId === null ? [] : RegistrationView::guestsOf($session, $viewerId),
            // What to look at before starting, for whoever runs the session.
            'start_checks' => $manage ? StartChecks::of($session) : [],
            'rules' => $session->rules,
            'cancellation_policy' => $session->cancellation_policy,
            'series' => self::openPlaySeries($session, $viewerId),
            // What the edit form starts from.
            'setup' => $base['can_edit'] ? self::openPlaySetup($session) : null,
            'game' => self::openPlayGame($session),
            'has_schedule' => $session->schedules()->whereNull('ended_at')->exists(),
        ];
    }

    /** Whether someone may open the session: its host, its players, or whoever its host lets find it. */
    public static function canViewOpenPlay(OpenPlaySession $session, ?int $viewerId, ?string $token = null): bool
    {
        if ($viewerId !== null && self::canManageOpenPlay($session, $viewerId)) {
            return true;
        }

        if ($viewerId !== null && $session->participants
            ->contains(fn ($p) => (int) $p->user_id === $viewerId && ! in_array($p->status, OpenPlayParticipant::OUT, true))) {
            return true;
        }

        if (! EventVisibility::canOpen($session, $viewerId, $token)) {
            return false;
        }

        // Players can look at a session that waits for its courts; it can't take them yet.
        if ($session->court_request_status === 'pending') {
            return true;
        }

        // Drafts stay invisible until published.
        if ($session->status === SessionStatus::Draft) {
            return false;
        }

        $legacy = self::openPlayStatus($session);

        return ! in_array($legacy, ['pending_approval', 'rejected'], true);
    }

    public static function courtFeePaid(OpenPlaySession $session): float
    {
        return max(0, (float) $session->feePayments
            ->where('kind', 'court_fee')
            ->where('status', 'confirmed')
            ->sum(fn ($payment) => (float) $payment->amount - (float) $payment->refunds->sum('amount')));
    }

    public static function participantFeePaid(OpenPlaySession $session, $participant): float
    {
        return max(0, (float) $session->feePayments
            ->where('kind', 'session_fee')
            ->where('open_play_participant_id', $participant->id)
            ->where('status', 'confirmed')
            ->sum(fn ($payment) => (float) $payment->amount - (float) $payment->refunds->sum('amount')));
    }

    public static function participantFeeStatus(OpenPlaySession $session, $participant): string
    {
        $payments = $session->feePayments
            ->where('kind', 'session_fee')
            ->where('open_play_participant_id', $participant->id);
        $paid = (float) $payments->where('status', 'confirmed')->sum('amount');
        $refunded = (float) $payments->where('status', 'confirmed')
            ->sum(fn ($payment) => (float) $payment->refunds->sum('amount'));
        $pending = $payments->where('status', 'pending')->isNotEmpty();

        if ($paid > 0 && $refunded >= $paid) {
            return 'refunded';
        }

        if ((float) $participant->fee_due <= 0) {
            return 'free';
        }

        if ($paid - $refunded >= (float) $participant->fee_due) {
            return 'paid';
        }

        return $pending ? 'pending' : 'unpaid';
    }

    public static function bookingDetail(Booking $booking): array
    {
        $booking->loadMissing(['payments.user', 'statusHistories.user', 'receipts.reviewer']);

        $payments = $booking->payments
            ->filter(fn (Payment $payment): bool => in_array($payment->status, ['verified', 'paid', 'refunded'], true))
            ->map(fn (Payment $payment): array => self::paymentRecord($payment))
            ->values()
            ->all();

        $adjustments = Refund::query()
            ->whereIn('payment_id', $booking->payments->pluck('id'))
            ->get()
            ->map(fn (Refund $refund): array => self::adjustment($refund))
            ->values()
            ->all();

        $history = $booking->statusHistories
            ->sortBy('created_at')
            ->map(fn ($entry): array => [
                'old_status' => $entry->from_status ? self::bookingStatus($entry->from_status) : null,
                'new_status' => self::bookingStatus($entry->to_status),
                'changed_by' => self::person($entry->user) ?? ['id' => '0', 'name' => 'System'],
                'reason' => $entry->reason,
                'changed_at' => $entry->created_at->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            ...self::booking($booking),
            'payments' => $payments,
            'adjustments' => $adjustments,
            'status_history' => $history,
        ];
    }

    /**
     * Hourly rate for one slot: the matching time-of-day rule, else the base rate.
     */
    public static function priceForSlot(Court $court, CarbonImmutable $startsAt, int $minutes): float
    {
        $weekday = $startsAt->dayOfWeek;
        $clock = $startsAt->format('H:i');

        $rule = $court->priceRules->first(function ($candidate) use ($weekday, $clock): bool {
            $dayMatches = $candidate->day_of_week === null || (int) $candidate->day_of_week === $weekday;
            $startsAt = self::clock($candidate->starts_at) ?? '00:00';
            $endsAt = self::clock($candidate->ends_at) ?? '24:00';

            return $dayMatches && $clock >= $startsAt && $clock < $endsAt;
        });

        $hourly = $rule ? (float) $rule->price : (float) $court->hourly_rate;

        return round($hourly * ($minutes / 60), 2);
    }
}
