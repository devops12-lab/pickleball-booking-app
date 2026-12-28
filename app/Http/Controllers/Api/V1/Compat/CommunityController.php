<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Booking;
use App\Models\Club;
use App\Models\ClubMember;
use App\Models\ClubMembershipPlan;
use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Services\BookingAvailabilityService;
use App\Services\FileUploadService;
use App\Support\Compat\CommunityRemoval;
use App\Support\Compat\CommunityView;
use App\Support\Compat\Contract;
use App\Support\Compat\MembershipView;
use App\Support\Compat\NotificationService;
use App\Support\Compat\PlayerBookingView;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The club directory, one club's page, and the courts a host can pick when
 * creating an open-play session (packages/mocks/src/handlers-open-play.ts).
 */
class CommunityController extends Controller
{
    use ApiResponse;

    /**
     * `GET /discovery/clubs?search=&city=&type=`
     *
     * Communities by default; venues only when asked for with type=venue. Your
     * own clubs still in review stay visible to you.
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = (int) $request->user()->id;
        $type = (string) $request->query('type', '');
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $city = mb_strtolower(trim((string) $request->query('city', '')));

        if ($type === 'venue') {
            $listings = Tenant::query()
                ->with(['venueProfile', 'subscription', 'courts'])
                ->get()
                ->filter(function (Tenant $tenant): bool {
                    $club = Contract::club($tenant);

                    return $tenant->venueProfile !== null
                        && $club['status'] === 'active'
                        && ! $club['read_only'];
                })
                ->map(fn (Tenant $tenant): array => CommunityView::venueListing($tenant));
        } else {
            $listings = Club::query()
                ->with('homeVenue')
                ->get()
                ->filter(fn (Club $club): bool => ($club->status ?: 'active') === 'active'
                    || CommunityView::canManageCommunity($club, $viewer))
                ->map(fn (Club $club): array => CommunityView::communityListing($club));
        }

        $listings = $listings
            ->filter(function (array $listing) use ($search, $city): bool {
                if ($search !== '') {
                    $haystack = mb_strtolower($listing['name'].' '.$listing['city'].' '.$listing['tagline']);

                    if (! str_contains($haystack, $search)) {
                        return false;
                    }
                }

                return $city === '' || mb_strtolower($listing['city']) === $city;
            })
            ->sortByDesc(fn (array $listing): string => sprintf(
                '%04d-%06d-%s',
                $listing['live_session_count'],
                $listing['member_count'],
                $listing['name'],
            ))
            ->values()
            ->all();

        return $this->successResponse(data: $listings);
    }

    /**
     * `GET /discovery/clubs/:type/:slug`
     *
     * A venue page is public; a community page only shows once it is active, or
     * to the people who run it.
     */
    public function show(Request $request, string $type, string $slug): JsonResponse
    {
        $viewer = $request->user()?->id;
        $viewerId = $viewer === null ? null : (int) $viewer;

        if (! in_array($type, ['venue', 'community'], true)) {
            return $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND);
        }

        if ($type === 'venue') {
            $tenant = Tenant::query()->where('slug', $slug)->first();

            if ($tenant === null) {
                return $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND);
            }

            $tenant->loadMissing(['venueProfile', 'subscription']);
            $club = Contract::club($tenant);

            if ($tenant->venueProfile === null || $club['status'] !== 'active' || $club['read_only']) {
                return $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND);
            }

            return $this->successResponse(data: CommunityView::venueProfile($tenant, $viewerId));
        }

        $club = Club::query()->where('slug', $slug)->first();

        if ($club === null) {
            return $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND);
        }

        $status = $club->status ?: 'active';
        $manager = CommunityView::canManageCommunity($club, $viewerId);

        if ($status !== 'active' && ! $manager) {
            return $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(data: CommunityView::communityProfile($club, $viewerId));
    }

    /**
     * `POST /communities/media` — store a club logo (up to 5 MB) or cover image
     * (up to 10 MB) and return its public URL for the club forms.
     *
     * A club row keeps a short URL for its logo and cover, so the picture itself
     * lives on the public disk instead of inside the clubs row.
     */
    public function uploadMedia(Request $request): JsonResponse
    {
        $viewer = (int) $request->user()->id;

        $canManageExisting = ClubMember::query()
            ->where('user_id', $viewer)
            ->whereIn('role', ['owner', 'admin'])
            ->where('status', 'active')
            ->exists();

        if (! $request->user()->canStartClub() && ! $canManageExisting) {
            return $this->errorResponse(
                message: CommunityView::START_CLUB_DENIED,
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $field = $request->hasFile('image')
            ? 'image'
            : ($request->hasFile('file') ? 'file' : 'image');

        $kind = strtolower(trim((string) ($request->input('kind') ?? $request->input('slot') ?? $request->input('type') ?? '')));
        // The logo is a small badge, the cover is a wide banner, and any other
        // club picture is treated like a cover.
        $maxMegabytes = $kind === 'logo' ? 5 : 10;
        $directory = match ($kind) {
            'logo' => 'communities/logos',
            'cover' => 'communities/covers',
            default => 'communities/media',
        };

        $request->validate([
            $field => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.($maxMegabytes * 1024)],
        ], [
            $field.'.uploaded' => "That image is too large for the server to accept. Use one under {$maxMegabytes} MB.",
            $field.'.max' => "Keep the image under {$maxMegabytes} MB.",
            $field.'.mimes' => 'Upload a JPG, PNG or WebP image.',
            $field.'.image' => 'That file is not a valid image. Use a JPG, PNG or WebP photo.',
        ]);

        $upload = app(FileUploadService::class);
        $path = $upload->upload($request->file($field), $directory);

        return $this->successResponse(
            data: [
                'url' => $upload->url($path),
                'path' => $path,
            ],
            message: 'Image uploaded.',
            code: Response::HTTP_CREATED,
        );
    }

    /**
     * `POST /communities` — start a community club.
     *
     * The creator becomes its owner and gets a free "Member" plan, the same
     * starter state the SPA's mock produces. CourtFlex review still applies.
     */
    public function store(Request $request): JsonResponse
    {
        if (! $request->user()->canStartClub()) {
            return $this->errorResponse(
                message: CommunityView::START_CLUB_DENIED,
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $viewer = (int) $request->user()->id;
        $input = $this->communityInput($request);
        $errors = $this->communityErrors($input, null);

        if ($errors !== []) {
            return $this->invalid($errors);
        }

        $values = $this->cleanCommunity($input);
        $club = DB::transaction(function () use ($values, $viewer): Club {
            $club = Club::query()->create($values + [
                'creator_id' => $viewer,
                'slug' => $this->uniqueSlug((string) $values['name']),
                'status' => 'pending_review',
            ]);

            ClubMembershipPlan::query()->create([
                'club_id' => $club->id,
                'name' => 'Member',
                'description' => 'Free.',
                'price' => 0,
                'currency' => Contract::CURRENCY,
                'duration_days' => null,
                'session_discount_percent' => 0,
                'perks' => [],
                'recommended' => false,
                'is_active' => true,
            ]);

            $member = ClubMember::query()->create([
                'club_id' => $club->id,
                'user_id' => $viewer,
                'role' => 'owner',
                'status' => 'active',
                'joined_at' => now(),
                'requested_at' => now(),
                'starts_at' => now(),
                'dues_due' => 0,
            ]);

            MembershipView::log($member, 'approved', $viewer, 'Started the club');

            return $club;
        });

        // A new club waits for review, so it lands in the Super Admins' bell the
        // same way a venue signup does.
        NotificationService::notifyAdmins(
            $viewer,
            'clubs',
            'club_signup',
            'New club waiting for review',
            "{$club->name} was started by {$request->user()->name} in {$club->city} and is waiting for review.",
            "/clubs/{$club->id}",
        );

        return $this->successResponse(data: CommunityView::communityProfile($club->fresh(), $viewer), code: 201);
    }

    /**
     * `PATCH /communities/:id` — edit a community's public details.
     */
    public function update(Request $request, Club $club): JsonResponse
    {
        $viewer = (int) $request->user()->id;

        if (! CommunityView::canManageCommunity($club, $viewer)) {
            return $this->errorResponse(
                message: "Only the club's admins can change its details.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $input = $this->communityInput($request);
        $errors = $this->communityErrors($input, $club);

        if ($errors !== []) {
            return $this->invalid($errors);
        }

        $club->update($this->cleanCommunity($input));

        return $this->successResponse(data: CommunityView::communityProfile($club->fresh(), $viewer));
    }

    /**
     * `DELETE /communities/:id` — a club's organizers remove it and everything
     * it hosted. Players' membership rows go with it.
     */
    public function destroy(Request $request, Club $club): JsonResponse
    {
        $viewer = (int) $request->user()->id;

        if (! CommunityView::canManageCommunity($club, $viewer)) {
            return $this->errorResponse(
                message: "Only the club's owners and admins can delete it.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if (($refusal = CommunityRemoval::refusal($club)) !== null) {
            return $this->errorResponse($refusal, code: Response::HTTP_CONFLICT);
        }

        $name = (string) $club->name;
        $removed = CommunityRemoval::purge($club);

        return $this->successResponse(
            data: ['deleted' => true, ...$removed],
            message: "{$name} was deleted.",
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function communityInput(Request $request): array
    {
        $input = $request->all();
        $options = is_array($input['payment_options'] ?? null) ? $input['payment_options'] : [];

        foreach (['gcash', 'maya'] as $wallet) {
            if (is_array($options[$wallet] ?? null)) {
                $options[$wallet]['account_number'] = str_replace(
                    ' ',
                    '',
                    (string) ($options[$wallet]['account_number'] ?? ''),
                );
            }
        }

        $input['payment_options'] = $options;

        return $input;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function communityErrors(array $input, ?Club $existing): array
    {
        $options = is_array($input['payment_options'] ?? null) ? $input['payment_options'] : [];
        $hasPayment = (bool) ($options['in_person'] ?? false)
            || is_array($options['gcash'] ?? null)
            || is_array($options['maya'] ?? null);

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'min:3'],
            'tagline' => ['required', 'string'],
            'description' => ['nullable', 'string'],
            'rules' => ['nullable', 'string'],
            'city' => ['required', 'string'],
            'province' => ['required', 'string'],
            'home_venue_id' => ['nullable', 'integer', 'exists:tenants,id'],
            'contact_email' => ['nullable', 'email'],
            'contact_phone' => ['nullable', 'string'],
            'join_policy' => ['required', 'in:open,approval'],
            'cancellation_hours' => ['required', 'integer', 'between:0,72'],
            // An inline logo may be up to 5 MB (about 6.99M base64 characters);
            // a cover up to 10 MB (about 13.98M). Stored links are far shorter.
            'logo_url' => ['nullable', 'string', 'max:6990507', 'regex:/^(data:image\/(png|jpeg|webp);base64,|https?:\/\/|\/storage\/)/'],
            'cover_url' => ['nullable', 'string', 'max:13981014', 'regex:/^(data:image\/(png|jpeg|webp);base64,|https?:\/\/|\/storage\/)/'],
            'waiver' => ['required', 'string', 'min:40', 'max:6000'],
            'payment_options.in_person' => ['boolean'],
            'payment_options.gcash' => ['nullable', 'array'],
            'payment_options.maya' => ['nullable', 'array'],
            'payment_options.instructions' => ['nullable', 'string', 'max:300'],
        ], [
            'name.min' => 'Give the club a name of at least 3 letters.',
            'home_venue_id.exists' => 'Choose a venue from the list.',
            'waiver.min' => 'Write the agreement members sign when they join (at least a few sentences).',
            'waiver.max' => 'Keep the agreement under 6,000 characters.',
        ]);

        $errors = $validator->errors()->toArray();

        if (! $hasPayment) {
            $errors['payment_options'] = ['Choose at least one way members can pay.'];
        }

        foreach (['gcash', 'maya'] as $wallet) {
            $row = is_array($options[$wallet] ?? null) ? $options[$wallet] : null;

            if ($row === null) {
                continue;
            }

            if (trim((string) ($row['account_name'] ?? '')) === '') {
                $errors[$wallet.'_name'] = ['Enter the account name members will see.'];
            }

            if (preg_match('/^09\d{9}$/', (string) ($row['account_number'] ?? '')) !== 1) {
                $errors[$wallet.'_number'] = ['Enter the 11-digit number, like 09171234567.'];
            }

            if (filled($row['qr_url'] ?? null)) {
                $qr = (string) $row['qr_url'];
                if (preg_match('/^data:image\/(png|jpeg|webp);base64,/', $qr) !== 1) {
                    $errors[$wallet.'_qr'] = ['Upload the QR code as a PNG, JPG or WebP image.'];
                } elseif (strlen($qr) > 700_000) {
                    $errors[$wallet.'_qr'] = ['That QR image is too large. Use one under 500 KB.'];
                }
            }
        }

        $name = trim((string) ($input['name'] ?? ''));
        $duplicate = Club::query()
            ->where('id', '!=', $existing?->id ?? 0)
            ->where(fn ($query) => $query->where('name', $name)->orWhere('slug', Str::slug($name)))
            ->exists();

        if ($name !== '' && $duplicate) {
            $errors['name'] = [$existing === null
                ? 'A club with this name already exists. Choose another name.'
                : 'A club with this name already exists.'];
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function cleanCommunity(array $input): array
    {
        $options = is_array($input['payment_options'] ?? null) ? $input['payment_options'] : [];
        $wallets = [];

        foreach (['gcash', 'maya'] as $wallet) {
            $row = is_array($options[$wallet] ?? null) ? $options[$wallet] : null;
            $wallets[$wallet] = $row === null ? null : [
                'account_name' => trim((string) ($row['account_name'] ?? '')),
                'account_number' => str_replace(' ', '', (string) ($row['account_number'] ?? '')),
                'qr_url' => $row['qr_url'] ?? null,
            ];
        }

        return [
            'name' => trim((string) $input['name']),
            'tagline' => trim((string) $input['tagline']),
            'description' => trim((string) ($input['description'] ?? '')),
            'rules' => trim((string) ($input['rules'] ?? '')),
            'city' => trim((string) $input['city']),
            'province' => trim((string) $input['province']),
            'home_venue_id' => filled($input['home_venue_id'] ?? null) ? (int) $input['home_venue_id'] : null,
            'contact_email' => trim((string) ($input['contact_email'] ?? '')),
            'contact_phone' => trim((string) ($input['contact_phone'] ?? '')),
            'join_policy' => (string) $input['join_policy'],
            'cancellation_hours' => (int) $input['cancellation_hours'],
            'logo' => $this->storeMedia($input['logo_url'] ?? null, 'clubs/logo'),
            'cover' => $this->storeMedia($input['cover_url'] ?? null, 'clubs/cover'),
            'waiver' => trim((string) $input['waiver']),
            'payment_options' => [
                'in_person' => (bool) ($options['in_person'] ?? false),
                'gcash' => $wallets['gcash'],
                'maya' => $wallets['maya'],
                'instructions' => trim((string) ($options['instructions'] ?? '')),
            ],
        ];
    }

    /**
     * A client that still posts its picture inline gets it written to the disk;
     * the club keeps the link. An uploaded link or null passes straight through.
     */
    private function storeMedia(?string $value, string $directory): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $upload = app(FileUploadService::class);
        $path = $upload->uploadDataUrl($value, $directory);

        return $path === null ? $value : $upload->url($path);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'club';
        $slug = mb_substr($base, 0, 48);
        $suffix = 1;

        while (Club::query()->where('slug', $slug)->exists()) {
            $suffix++;
            $slug = mb_substr($base, 0, 44).'-'.$suffix;
        }

        return $slug;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function invalid(array $errors): JsonResponse
    {
        return $this->errorResponse(
            message: 'The given data was invalid.',
            errors: $errors,
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    /**
     * `GET /venues/:venue/court-options?starts_at=&ends_at=&exclude_session=`
     *
     * Every active court with whether it is free for that range, why not, and
     * the price for the range. Checked again when the session is saved.
     */
    public function courtOptions(Request $request, string $venue): JsonResponse
    {
        $tenant = $this->findVenue($venue);

        if ($tenant === null) {
            return $this->errorResponse(message: 'Venue not found.', code: Response::HTTP_NOT_FOUND);
        }

        $club = Contract::club($tenant);

        if ($club['status'] !== 'active' || $club['read_only']) {
            return $this->errorResponse(message: 'Venue not found.', code: Response::HTTP_NOT_FOUND);
        }

        $rawStart = trim((string) $request->query('starts_at', ''));
        $rawEnd = trim((string) $request->query('ends_at', ''));
        $errors = [];

        if ($rawStart === '') {
            $errors['starts_at'][] = 'Choose the start time.';
        }

        if ($rawEnd === '') {
            $errors['ends_at'][] = 'Choose the end time.';
        }

        $timezone = (string) $club['timezone'];
        $start = null;
        $end = null;

        if ($errors === []) {
            try {
                $start = CarbonImmutable::parse($rawStart)->setTimezone($timezone);
                $end = CarbonImmutable::parse($rawEnd)->setTimezone($timezone);
            } catch (Throwable) {
                $errors['starts_at'][] = 'Choose the start time.';
            }
        }

        if ($start !== null && $end !== null && $end->lessThanOrEqualTo($start)) {
            $errors['ends_at'][] = 'The end must be after the start.';
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $minutes = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60);
        $exclude = trim((string) $request->query('exclude_session', ''));
        $viewerId = $request->user('sanctum')?->id;

        $tenant->loadMissing('courts.operatingHours', 'courts.priceRules');
        $options = $tenant->courts
            ->filter(fn (Court $court): bool => Contract::court($court)['status'] === 'active')
            ->map(function (Court $court) use ($start, $end, $minutes, $timezone, $exclude, $viewerId): array {
                return [
                    'id' => (string) $court->id,
                    'name' => (string) $court->name,
                    'indoor_outdoor' => $court->court_type === 'outdoor' ? 'outdoor' : 'indoor',
                    'available' => ($reason = $this->unavailableReason($court, $start, $end, $timezone, $exclude, $viewerId)) === null,
                    'reason' => $reason,
                    'price' => PlayerBookingView::lines($court, $start, $minutes)[1],
                ];
            })
            ->values()
            ->all();

        return $this->successResponse(data: $options);
    }

    /**
     * `GET /venues/:venue/hours?date=YYYY-MM-DD`
     *
     * When the venue's courts are open that day, so the session time pickers
     * offer only those hours. A 06:00-03:00 day closes the next morning, so
     * the close instant is what callers should trust, not its clock time.
     */
    public function hours(Request $request, string $venue): JsonResponse
    {
        $tenant = $this->findVenue($venue);

        if ($tenant === null) {
            return $this->errorResponse(message: 'Venue not found.', code: Response::HTTP_NOT_FOUND);
        }

        $club = Contract::club($tenant);

        if ($club['status'] !== 'active' || $club['read_only']) {
            return $this->errorResponse(message: 'Venue not found.', code: Response::HTTP_NOT_FOUND);
        }

        $timezone = (string) $club['timezone'];
        $raw = trim((string) $request->query('date', ''));

        try {
            $date = $raw !== '' ? CarbonImmutable::parse($raw, $timezone) : CarbonImmutable::now($timezone);
        } catch (Throwable) {
            return $this->errorResponse(
                message: 'Choose a date.',
                errors: ['date' => ['Choose a date.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $tenant->loadMissing('courts.operatingHours');
        $day = $date->toDateString();

        $spans = $tenant->courts
            ->filter(fn (Court $court): bool => Contract::court($court)['status'] === 'active')
            ->map(fn (Court $court) => collect(Contract::hours($court))->firstWhere('weekday', $date->dayOfWeek))
            ->filter(fn (?array $hours): bool => $hours !== null && ! $hours['is_closed'] && $hours['opens_at'] && $hours['closes_at'])
            ->map(fn (array $hours): array => ['opens_at' => (string) $hours['opens_at'], 'closes_at' => (string) $hours['closes_at']])
            ->values()
            ->all();

        if ($spans === []) {
            return $this->successResponse(data: ['date' => $day, 'opens_at' => null, 'closes_at' => null]);
        }

        [$open, $close] = Contract::widestWindow($day, $spans, $timezone);

        return $this->successResponse(data: [
            'date' => $day,
            'opens_at' => $open->toIso8601String(),
            'closes_at' => $close->toIso8601String(),
        ]);
    }

    /**
     * A venue by slug or id, with the relations the public views read.
     */
    private function findVenue(string $venue): ?Tenant
    {
        $tenant = Tenant::query()->where('slug', $venue)->first();

        if ($tenant === null && ctype_digit($venue)) {
            $tenant = Tenant::query()->find((int) $venue);
        }

        return $tenant?->loadMissing(['venueProfile', 'subscription']);
    }

    /**
     * Why a court cannot host that range, or null when it can.
     */
    private function unavailableReason(
        Court $court,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $timezone,
        string $exclude,
        ?int $viewerId,
    ): ?string {
        $status = Contract::court($court)['status'];

        if ($status !== 'active') {
            return $status === 'maintenance' ? 'Under maintenance.' : 'Not taking bookings.';
        }

        // Compare instants, not clock strings: a court open 06:00-03:00 would
        // otherwise look closed for every session that ends after 03:00.
        if (! app(BookingAvailabilityService::class)->isWithinOperatingHours($court, $start, $end)) {
            $hours = collect(Contract::hours($court))->firstWhere('weekday', $start->dayOfWeek);

            return $hours && ! $hours['is_closed'] && $hours['opens_at'] && $hours['closes_at']
                ? "Outside opening hours ({$hours['opens_at']}–{$hours['closes_at']})."
                : 'Closed that day.';
        }

        // Bookings and sessions are stored in UTC.
        $utcStart = $start->utc();
        $utcEnd = $end->utc();

        $booking = Booking::query()
            ->where('court_id', $court->id)
            ->whereIn('status', ['pending', 'confirmed'])
            // Hosts play on courts they booked, so their own booking isn't in the way.
            ->when($viewerId !== null, fn ($query) => $query->where(fn ($others) => $others
                ->whereNull('user_id')
                ->orWhere('user_id', '!=', $viewerId)))
            ->where('starts_at', '<', $utcEnd)
            ->where('ends_at', '>', $utcStart)
            ->orderBy('starts_at')
            ->first();

        if ($booking !== null) {
            return 'Taken '.$this->range($booking->starts_at, $booking->ends_at, $timezone).'.';
        }

        $session = OpenPlaySession::query()
            ->whereIn('status', CommunityView::ACTIVE_SESSION_STATUSES)
            ->where('starts_at', '<', $utcEnd)
            ->where('ends_at', '>', $utcStart)
            ->when($exclude !== '' && ctype_digit($exclude), fn ($query) => $query->where('id', '!=', (int) $exclude))
            ->whereHas('courts', fn ($query) => $query->where('courts.id', $court->id))
            ->orderBy('starts_at')
            ->first();

        if ($session !== null) {
            return 'Taken by open play '.$this->range($session->starts_at, $session->ends_at, $timezone).'.';
        }

        $excludedId = ctype_digit($exclude) ? (int) $exclude : null;

        return app(BookingAvailabilityService::class)->hasConflictingEvent($court, $start, $end, $excludedId)
            ? 'Taken by another event.'
            : null;
    }

    /** Stored times are UTC, so they are shown in the venue's own time. */
    private function range(CarbonInterface $from, CarbonInterface $to, string $timezone): string
    {
        return $from->copy()->setTimezone($timezone)->format('g:i A').' to '.$to->copy()->setTimezone($timezone)->format('g:i A');
    }
}
