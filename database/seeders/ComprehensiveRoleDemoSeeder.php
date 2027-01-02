<?php

namespace Database\Seeders;

use App\Services\Sync\SyncChangeTracker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Idempotent demo-data seeder covering the player, owner (venue/tenant),
 * staff, and organizer domains. Safe to re-run: every row is written with
 * updateOrInsert against deterministic ids or natural keys.
 */
class ComprehensiveRoleDemoSeeder extends Seeder
{
    private int $arenaTenantId;

    private int $secondTenantId;

    private int $arenaFacilityId;

    private int $secondFacilityId;

    private int $adminId;

    /** @var array<string, int> */
    private array $courts = [];

    /** @var array<string, int> */
    private array $users = [];

    /** @var list<int> */
    private array $players = [];

    /** @var list<string> */
    private array $barangays = [];

    /** @var array<string, int> */
    private array $clubs = [];

    /** @var array<string, int> */
    private array $bookings = [];

    /** @var array<string, int> */
    private array $payments = [];

    /** @var array<string, int> */
    private array $sessions = [];

    /** @var array<string, int> */
    private array $tournaments = [];

    /** @var array<string, int> */
    private array $openPlayParticipants = [];

    /** @var array<string, int> */
    private array $openPlayTeams = [];

    /** @var array<string, int> */
    private array $openPlayMatches = [];

    /** @var array<string, int> */
    private array $tournamentParticipants = [];

    /** @var array<string, int> */
    private array $matches = [];

    /** @var array<string, list<string>> */
    private array $columnsCache = [];

    public function run(): void
    {
        $this->call(DemoUsersSeeder::class);

        SyncChangeTracker::withoutAutoTracking(function (): void {
            DB::transaction(function (): void {
                $this->resolveBaseRecords();
                $this->seedVenuesAndCourts();
                $this->seedUsersAndProfiles();
                $this->seedSubscriptionsAndFinance();
                $this->seedClubs();
                $this->seedTournaments();
                $this->seedOpenPlay();
                $this->seedBookingsAndPayments();
                $this->seedMatchesAndRatings();
                $this->seedFeedAndFeedback();
                $this->seedPlatformOperations();
            });
        });
    }

    private function resolveBaseRecords(): void
    {
        $this->arenaTenantId = (int) DB::table('tenants')
            ->where('slug', 'courtflex-demo-arena')
            ->value('id');
        $this->arenaFacilityId = (int) DB::table('facilities')
            ->where('tenant_id', $this->arenaTenantId)
            ->where('slug', 'demo-main-hall')
            ->value('id');

        $this->users = [
            'player' => $this->userId('player@demo.courtflex.test'),
            'owner' => $this->userId('owner@demo.courtflex.test'),
            'manager' => $this->userId('staff.manager@demo.courtflex.test'),
            'frontdesk' => $this->userId('staff.frontdesk@demo.courtflex.test'),
            'scorer' => $this->userId('staff.scorer@demo.courtflex.test'),
            'organizer' => $this->userId('organizer@demo.courtflex.test'),
        ];

        $adminId = DB::table('users')->where('email', 'admin@courtflex.test')->value('id');
        $this->adminId = (int) ($adminId ?: DB::table('users')->min('id'));
        $this->users['admin'] = $this->adminId;

        $this->barangays = DB::table('geo_locations')
            ->where('level', 'barangay')
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        if ($this->barangays === []) {
            $this->barangays = ['b-072230026', 'b-072230027'];
        }

        $this->players = [$this->users['player']];
    }

    private function seedVenuesAndCourts(): void
    {
        $this->put('tenants', ['slug' => 'courtflex-demo-court-club'], [
            'name' => 'CourtFlex Demo Court Club',
            'business_email' => 'club@demo.courtflex.test',
            'business_phone' => '+63 917 000 0002',
            'address' => '25 Rally Street, Cebu City',
            'status' => 'active',
        ]);
        $this->secondTenantId = (int) DB::table('tenants')
            ->where('slug', 'courtflex-demo-court-club')
            ->value('id');

        $barangayId = $this->barangays[0] ?? null;

        $this->put('venue_profiles', ['tenant_id' => $this->arenaTenantId], [
            'tagline' => 'Premier indoor & outdoor pickleball courts.',
            'description' => 'Demo facility seeded for local testing and walkthroughs.',
            'rules' => 'Non-marking court shoes required. Please arrive 10 minutes early.',
            'contact_email' => 'arena@demo.courtflex.test',
            'contact_phone' => '+63 917 000 0001',
            'address' => '100 Pickleball Drive, BGC',
            'city' => 'Taguig',
            'province' => 'Metro Manila',
            'barangay_id' => $barangayId,
            'timezone' => 'Asia/Manila',
            'status' => 'active',
            'latitude' => 14.5513,
            'longitude' => 121.0476,
            'amenities' => $this->json(['Parking', 'Showers', 'Locker rooms', 'Wi-Fi', 'Cafe']),
            'settings' => $this->json([
                'booking_hold_minutes' => 15,
                'auto_confirm' => false,
                'currency' => 'PHP',
                'show_ratings' => true,
            ]),
        ]);

        $this->put('venue_profiles', ['tenant_id' => $this->secondTenantId], [
            'tagline' => 'Friendly neighborhood pickleball courts in Cebu.',
            'description' => 'Second demo venue used to exercise multi-tenant owner views.',
            'rules' => 'Bring your own paddle. Water station available.',
            'contact_email' => 'club@demo.courtflex.test',
            'contact_phone' => '+63 917 000 0002',
            'address' => '25 Rally Street, Cebu City',
            'city' => 'Cebu City',
            'province' => 'Cebu',
            'barangay_id' => $this->barangays[1] ?? $barangayId,
            'timezone' => 'Asia/Manila',
            'status' => 'active',
            'latitude' => 10.3157,
            'longitude' => 123.8854,
            'amenities' => $this->json(['Parking', 'Restrooms', 'Water station']),
            'settings' => $this->json([
                'booking_hold_minutes' => 10,
                'auto_confirm' => true,
                'currency' => 'PHP',
            ]),
        ]);

        $this->put('facilities', [
            'tenant_id' => $this->arenaTenantId,
            'slug' => 'demo-main-hall',
        ], [
            'name' => 'Demo Main Hall',
            'description' => 'Indoor championship hall with two show courts.',
            'phone' => '+63 917 000 0001',
            'email' => 'arena@demo.courtflex.test',
            'address' => '100 Pickleball Drive, BGC',
            'city' => 'Taguig',
            'state' => 'Metro Manila',
            'postal_code' => '1634',
            'latitude' => 14.5513,
            'longitude' => 121.0476,
            'is_active' => 1,
        ]);

        $this->put('facilities', [
            'tenant_id' => $this->secondTenantId,
            'slug' => 'demo-court-club-hall',
        ], [
            'name' => 'Court Club Hall',
            'description' => 'Four covered community courts with open-air viewing deck.',
            'phone' => '+63 917 000 0002',
            'email' => 'club@demo.courtflex.test',
            'address' => '25 Rally Street',
            'city' => 'Cebu City',
            'state' => 'Cebu',
            'postal_code' => '6000',
            'latitude' => 10.3157,
            'longitude' => 123.8854,
            'is_active' => 1,
        ]);

        $this->secondFacilityId = (int) DB::table('facilities')
            ->where('tenant_id', $this->secondTenantId)
            ->where('slug', 'demo-court-club-hall')
            ->value('id');

        $courtDefinitions = [
            'arena1' => [
                'tenant_id' => $this->arenaTenantId,
                'facility_id' => $this->arenaFacilityId,
                'name' => 'Demo Court 1',
                'court_code' => 'DC-01',
                'court_type' => 'indoor',
                'surface_type' => 'acrylic',
                'hourly_rate' => 500,
            ],
            'arena2' => [
                'tenant_id' => $this->arenaTenantId,
                'facility_id' => $this->arenaFacilityId,
                'name' => 'Demo Court 2',
                'court_code' => 'DC-02',
                'court_type' => 'outdoor',
                'surface_type' => 'concrete',
                'hourly_rate' => 400,
            ],
            'club1' => [
                'tenant_id' => $this->secondTenantId,
                'facility_id' => $this->secondFacilityId,
                'name' => 'Club Court A',
                'court_code' => 'CC-A',
                'court_type' => 'indoor',
                'surface_type' => 'cushioned acrylic',
                'hourly_rate' => 350,
            ],
            'club2' => [
                'tenant_id' => $this->secondTenantId,
                'facility_id' => $this->secondFacilityId,
                'name' => 'Club Court B',
                'court_code' => 'CC-B',
                'court_type' => 'outdoor',
                'surface_type' => 'concrete',
                'hourly_rate' => 300,
            ],
        ];

        foreach ($courtDefinitions as $key => $court) {
            $this->put('courts', [
                'tenant_id' => $court['tenant_id'],
                'facility_id' => $court['facility_id'],
                'name' => $court['name'],
            ], [
                'court_code' => $court['court_code'],
                'court_type' => $court['court_type'],
                'surface_type' => $court['surface_type'],
                'hourly_rate' => $court['hourly_rate'],
                'status' => 'active',
                'is_active' => 1,
                'version' => 1,
            ]);

            $this->courts[$key] = (int) DB::table('courts')
                ->where('tenant_id', $court['tenant_id'])
                ->where('name', $court['name'])
                ->value('id');
        }

        $fronts = [
            'arena' => [
                'tenant_id' => $this->arenaTenantId,
                'tagline' => 'Book. Play. Compete.',
                'description' => 'Premium pickleball courts in the heart of BGC.',
                'logo' => '/images/demo/arena-logo.png',
                'cover_image' => '/images/demo/arena-cover.jpg',
                'contact_email' => 'arena@demo.courtflex.test',
                'contact_phone' => '+63 917 000 0001',
                'contact_address' => '100 Pickleball Drive, BGC, Taguig',
                'is_open' => 1,
            ],
            'club' => [
                'tenant_id' => $this->secondTenantId,
                'tagline' => 'Your neighborhood court club.',
                'description' => 'Play all day at Cebu\'s friendliest pickleball courts.',
                'logo' => '/images/demo/club-logo.png',
                'cover_image' => '/images/demo/club-cover.jpg',
                'contact_email' => 'club@demo.courtflex.test',
                'contact_phone' => '+63 917 000 0002',
                'contact_address' => '25 Rally Street, Cebu City',
                'is_open' => 1,
            ],
        ];

        foreach ($fronts as $key => $front) {
            $this->put('court_fronts', ['tenant_id' => $front['tenant_id']], $front);
            $frontId = (int) DB::table('court_fronts')
                ->where('tenant_id', $front['tenant_id'])
                ->value('id');

            $socials = $key === 'arena'
                ? [
                    ['facebook', 'Facebook', 'https://facebook.com/courtflexdemo'],
                    ['instagram', 'Instagram', 'https://instagram.com/courtflexdemo'],
                    ['website', 'Website', 'https://arena.demo.courtflex.test'],
                ]
                : [
                    ['facebook', 'Facebook', 'https://facebook.com/courtflexclubdemo'],
                    ['instagram', 'Instagram', 'https://instagram.com/courtflexclubdemo'],
                ];

            foreach ($socials as $index => $social) {
                $id = 5001 + ($key === 'arena' ? 0 : 10) + $index;
                $this->put('storefront_social_links', ['id' => $id], [
                    'court_front_id' => $frontId,
                    'platform' => $social[0],
                    'display_name' => $social[1],
                    'url' => $social[2],
                    'sort_order' => $index + 1,
                    'is_active' => 1,
                ]);
            }
        }

        $imageIndex = 1;
        foreach ($this->courts as $key => $courtId) {
            for ($position = 1; $position <= 2; $position++) {
                $id = 5000 + $imageIndex++;
                $this->put('court_images', ['id' => $id], [
                    'court_id' => $courtId,
                    'image_path' => "/images/demo/{$key}-{$position}.jpg",
                    'sort_order' => $position,
                ]);
            }

            for ($day = 0; $day < 7; $day++) {
                $this->put('court_operating_hours', [
                    'court_id' => $courtId,
                    'day_of_week' => $day,
                ], [
                    'open_time' => $day === 0 ? '07:00:00' : '06:00:00',
                    'close_time' => $day === 0 ? '21:00:00' : '23:00:00',
                    'is_closed' => 0,
                ]);
            }
        }

        $this->put('court_price_rules', ['id' => 5001], [
            'court_id' => $this->courts['arena1'],
            'day_of_week' => 6,
            'starts_at' => '17:00',
            'ends_at' => '23:00',
            'price' => 650,
        ]);
        $this->put('court_price_rules', ['id' => 5002], [
            'court_id' => $this->courts['arena1'],
            'day_of_week' => 0,
            'starts_at' => '06:00',
            'ends_at' => '23:00',
            'price' => 600,
        ]);
        $this->put('court_price_rules', ['id' => 5003], [
            'court_id' => $this->courts['arena2'],
            'day_of_week' => 6,
            'starts_at' => '17:00',
            'ends_at' => '23:00',
            'price' => 520,
        ]);
        $this->put('court_price_rules', ['id' => 5004], [
            'court_id' => $this->courts['club1'],
            'day_of_week' => null,
            'starts_at' => '18:00',
            'ends_at' => '23:00',
            'price' => 450,
        ]);
        $this->put('court_price_rules', ['id' => 5005], [
            'court_id' => $this->courts['club2'],
            'day_of_week' => 6,
            'starts_at' => '08:00',
            'ends_at' => '20:00',
            'price' => 380,
        ]);

        $this->put('court_blocked_schedules', ['id' => 5001], [
            'court_id' => $this->courts['arena1'],
            'tenant_id' => $this->arenaTenantId,
            'starts_at' => now()->addDays(3)->setTime(8, 0),
            'ends_at' => now()->addDays(3)->setTime(12, 0),
            'reason' => 'Resurfacing maintenance',
            'created_by' => $this->users['owner'],
            'version' => 1,
        ]);
        $this->put('court_blocked_schedules', ['id' => 5002], [
            'court_id' => $this->courts['club2'],
            'tenant_id' => $this->secondTenantId,
            'starts_at' => now()->addDays(5)->setTime(13, 0),
            'ends_at' => now()->addDays(5)->setTime(17, 0),
            'reason' => 'Private league finals',
            'created_by' => $this->adminId,
            'version' => 1,
        ]);

        $this->put('announcements', ['id' => 5001], [
            'title' => 'Holiday Court Hours',
            'message' => 'Courts will open at 8:00 AM on the upcoming holiday.',
            'audience' => 'everyone',
            'tone' => 'info',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->addDays(20),
            'created_by' => $this->adminId,
        ]);
        $this->put('announcements', ['id' => 5002], [
            'title' => 'New Owner Payout Schedule',
            'message' => 'Payouts now settle every Tuesday and Friday.',
            'audience' => 'owners',
            'tone' => 'info',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
            'created_by' => $this->adminId,
        ]);
        $this->put('announcements', ['id' => 5003], [
            'title' => 'Open Play Fairness Update',
            'message' => 'Queue fairness now weights consecutive games more heavily.',
            'audience' => 'players',
            'tone' => 'warning',
            'starts_at' => now()->subDays(4),
            'ends_at' => now()->addDays(14),
            'created_by' => $this->adminId,
        ]);

        $this->put('advertisements', ['id' => 5001], [
            'title' => 'Pro Paddles Summer Sale',
            'tagline' => 'Up to 30% off selected paddles for demo players.',
            'advertiser' => 'Demo Sports Co.',
            'image_path' => '/images/demo/ad-paddles.jpg',
            'link_url' => 'https://example.test/paddles',
            'cta_label' => 'Shop now',
            'is_active' => 1,
            'sort_order' => 1,
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->addDays(25),
            'created_by' => $this->adminId,
        ]);
        $this->put('advertisements', ['id' => 5002], [
            'title' => 'Book a Coaching Session',
            'tagline' => 'Certified coaches available at both demo venues.',
            'advertiser' => 'CourtFlex Academy',
            'image_path' => '/images/demo/ad-coaching.jpg',
            'link_url' => 'https://example.test/coaching',
            'cta_label' => 'Find a coach',
            'is_active' => 1,
            'sort_order' => 2,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->addDays(30),
            'created_by' => $this->adminId,
        ]);
    }

    private function put(string $table, array $keys, array $values): void
    {
        $columns = $this->columns($table);

        if (in_array('created_at', $columns, true) && ! array_key_exists('created_at', $values)) {
            $values['created_at'] = now();
        }

        if (in_array('updated_at', $columns, true) && ! array_key_exists('updated_at', $values)) {
            $values['updated_at'] = now();
        }

        DB::table($table)->updateOrInsert($keys, $values);
    }

    /**
     * @return list<string>
     */
    private function columns(string $table): array
    {
        return $this->columnsCache[$table] ??= DB::getSchemaBuilder()->getColumnListing($table);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function userId(string $email): int
    {
        return (int) DB::table('users')->where('email', $email)->value('id');
    }

    private function roleId(string $name): int
    {
        return (int) DB::table('roles')->where('name', $name)->value('id');
    }

    private function permissionId(string $name): int
    {
        return (int) DB::table('permissions')->where('name', $name)->value('id');
    }

    private function seedUsersAndProfiles(): void
    {
        $extraAccounts = [
            'owner2@demo.courtflex.test' => [
                'key' => 'owner2',
                'name' => 'Demo Owner Two',
                'phone' => '+63 917 000 0201',
                'organizer_status' => null,
            ],
            'organizer2@demo.courtflex.test' => [
                'key' => 'organizer2',
                'name' => 'Demo Organizer Two',
                'phone' => '+63 917 000 0401',
                'organizer_status' => 'approved',
            ],
            'applicant.organizer@demo.courtflex.test' => [
                'key' => 'applicant',
                'name' => 'Demo Applicant Organizer',
                'phone' => '+63 917 000 0402',
                'organizer_status' => 'pending',
            ],
            'player2@demo.courtflex.test' => ['key' => 'player2', 'name' => 'Maria Santos', 'phone' => '+63 917 000 0101', 'organizer_status' => null],
            'player3@demo.courtflex.test' => ['key' => 'player3', 'name' => 'Joshua Reyes', 'phone' => '+63 917 000 0102', 'organizer_status' => null],
            'player4@demo.courtflex.test' => ['key' => 'player4', 'name' => 'Andrea Cruz', 'phone' => '+63 917 000 0103', 'organizer_status' => null],
            'player5@demo.courtflex.test' => ['key' => 'player5', 'name' => 'Miguel Bautista', 'phone' => '+63 917 000 0104', 'organizer_status' => null],
            'player6@demo.courtflex.test' => ['key' => 'player6', 'name' => 'Sofia Garcia', 'phone' => '+63 917 000 0105', 'organizer_status' => null],
            'player7@demo.courtflex.test' => ['key' => 'player7', 'name' => 'Daniel Mendoza', 'phone' => '+63 917 000 0106', 'organizer_status' => null],
            'player8@demo.courtflex.test' => ['key' => 'player8', 'name' => 'Isabella Ramos', 'phone' => '+63 917 000 0107', 'organizer_status' => null],
        ];

        $playerKeys = ['player2', 'player3', 'player4', 'player5', 'player6', 'player7', 'player8'];
        $profileIndex = 1;

        foreach ($extraAccounts as $email => $account) {
            $values = [
                'name' => $account['name'],
                'phone' => $account['phone'],
                'password' => Hash::make(DemoUsersSeeder::DEMO_PASSWORD),
                'account_status' => 'active',
                'email_verified_at' => now()->subDays(30),
                'auth_provider' => 'password',
                'organizer_status' => $account['organizer_status'],
                'organizer_approved_at' => $account['organizer_status'] === 'approved' ? now()->subDays(15) : null,
                'last_active_at' => now()->subHours(2),
                'feed_seen_at' => now()->subHours(3),
                'version' => 1,
            ];

            $this->put('users', ['email' => $email], $values);
            $this->users[$account['key']] = $this->userId($email);

            if (in_array($account['key'], $playerKeys, true)) {
                $this->players[] = $this->users[$account['key']];
            }
        }

        $ownerRoleId = $this->roleId('owner');
        $organizerRoleId = $this->roleId('organizer');

        $this->put('tenant_users', [
            'tenant_id' => $this->secondTenantId,
            'user_id' => $this->users['owner2'],
        ], [
            'role_id' => $ownerRoleId,
            'staff_role' => null,
            'status' => 'active',
        ]);

        $this->put('tenant_users', [
            'tenant_id' => $this->arenaTenantId,
            'user_id' => $this->users['organizer2'],
        ], [
            'role_id' => $organizerRoleId,
            'staff_role' => null,
            'status' => 'active',
        ]);

        $skillLevels = [
            'player2' => 'advanced',
            'player3' => 'intermediate',
            'player4' => 'beginner',
            'player5' => 'advanced',
            'player6' => 'intermediate',
            'player7' => 'beginner',
            'player8' => 'intermediate',
        ];
        $nicknames = [
            'player' => 'Demo Player',
            'player2' => 'Maria',
            'player3' => 'Josh',
            'player4' => 'Andy',
            'player5' => 'Migz',
            'player6' => 'Sofia',
            'player7' => 'Dan',
            'player8' => 'Bella',
        ];

        foreach ($this->players as $userId) {
            $name = (string) DB::table('users')->where('id', $userId)->value('name');
            $key = array_search($userId, $this->users, true);
            $key = is_string($key) ? $key : 'player';
            $skill = $skillLevels[$key] ?? ($key === 'player' ? 'intermediate' : 'beginner');
            $formats = $profileIndex % 3 === 0 ? ['doubles'] : ['singles', 'doubles'];
            $times = $profileIndex % 2 === 0 ? ['morning', 'evening'] : ['evening', 'weekends'];
            $statistics = $this->playStatistics($profileIndex);

            $profile = [
                'display_name' => $name,
                'skill_level' => $skill,
                'bio' => "{$name} enjoys playing pickleball with the demo community.",
                'play_formats' => $this->json($formats),
                'preferred_times' => $this->json($times),
                'visibility' => 'public',
                'location_verified' => $profileIndex % 2 === 0 ? 1 : 0,
                'barangay_id' => $this->barangays[$profileIndex % count($this->barangays)],
                'avatar_style' => 'classic',
                'in_game_name' => $nicknames[$key] ?? $name,
                'avatar_frame' => $profileIndex === 1 ? 'champion' : 'classic',
                'onboarded_at' => now()->subDays(40 - $profileIndex),
                'version' => 1,
                'dupr_id' => $profileIndex <= 3 ? sprintf('DEMO-DUPR-%04d', $profileIndex) : null,
            ];

            if ($key === 'player') {
                unset($profile['dupr_id']);
            }

            $this->put('player_profiles', ['user_id' => $userId], $profile);

            $this->put('player_statistics', ['user_id' => $userId], [
                'matches_played' => $statistics['matches_played'],
                'matches_won' => $statistics['matches_won'],
                'matches_lost' => $statistics['matches_lost'],
                'tournaments_played' => $statistics['tournaments_played'],
                'tournaments_won' => $statistics['tournaments_won'],
                'current_rating' => $statistics['current_rating'],
                'singles_rating' => $statistics['singles_rating'],
                'doubles_rating' => $statistics['doubles_rating'],
                'singles_matches' => $statistics['singles_matches'],
                'singles_wins' => $statistics['singles_wins'],
                'singles_losses' => $statistics['singles_losses'],
                'doubles_matches' => $statistics['doubles_matches'],
                'doubles_wins' => $statistics['doubles_wins'],
                'doubles_losses' => $statistics['doubles_losses'],
            ]);

            $this->put('player_location_histories', ['id' => 5000 + $profileIndex], [
                'user_id' => $userId,
                'from_barangay_id' => $profileIndex % 2 === 0 ? ($this->barangays[0] ?? null) : null,
                'to_barangay_id' => $this->barangays[$profileIndex % count($this->barangays)],
            ]);

            $profileIndex++;
        }

        $today = now()->toDateString();
        $rankingIndex = 1;
        foreach ($this->players as $offset => $userId) {
            $this->put('player_rankings', ['id' => 5000 + $rankingIndex], [
                'user_id' => $userId,
                'category' => 'general',
                'rank' => $rankingIndex,
                'points' => 1400 - ($rankingIndex * 55),
                'recorded_date' => $today,
                'scope' => 'city',
                'area_id' => $this->barangays[0] ?? '',
            ]);
            $rankingIndex++;
        }

        $this->put('player_rankings', ['id' => 5009], [
            'user_id' => $this->users['player2'],
            'category' => 'doubles',
            'rank' => 1,
            'points' => 1480,
            'recorded_date' => $today,
            'scope' => 'barangay',
            'area_id' => $this->barangays[0] ?? '',
        ]);

        $this->put('rating_rules', ['id' => 1], [
            'initial' => 1200,
            'provisional_matches' => 5,
            'k_provisional' => 32,
            'k_established' => 24,
            'minimum_matches' => 2,
        ]);

        $this->put('rating_adjustments', ['id' => 5001], [
            'player_id' => $this->users['player2'],
            'adjusted_by' => $this->adminId,
            'type' => 'manual',
            'old_rating' => 1310,
            'new_rating' => 1350,
            'reason' => 'Verified tournament placement adjustment.',
        ]);
        $this->put('rating_adjustments', ['id' => 5002], [
            'player_id' => $this->users['player5'],
            'adjusted_by' => $this->adminId,
            'type' => 'calibration',
            'old_rating' => 1325,
            'new_rating' => 1300,
            'reason' => 'Season rating recalibration for demo purposes.',
        ]);

        $permissionIds = DB::table('permissions')->orderBy('id')->limit(3)->pluck('id')->all();
        $permissionHolders = [$this->users['manager'], $this->users['frontdesk'], $this->users['organizer2']];
        foreach ($permissionHolders as $index => $userId) {
            if (! isset($permissionIds[$index])) {
                continue;
            }

            $this->put('user_permissions', ['id' => 5001 + $index], [
                'user_id' => $userId,
                'permission_id' => $permissionIds[$index],
                'tenant_id' => $this->arenaTenantId,
                'is_revoked' => 0,
            ]);
        }

        $this->put('user_suspensions', ['id' => 5001], [
            'user_id' => $this->users['player7'],
            'suspended_by' => $this->adminId,
            'reason' => 'Repeated no-shows for booked courts (demo record).',
            'suspended_at' => now()->subDays(2),
            'lifted_at' => null,
            'lifted_by' => null,
            'lift_reason' => null,
        ]);
        $this->put('user_suspensions', ['id' => 5002], [
            'user_id' => $this->users['player8'],
            'suspended_by' => $this->adminId,
            'reason' => 'Payment dispute pending review (demo record).',
            'suspended_at' => now()->subDays(20),
            'lifted_at' => now()->subDays(15),
            'lifted_by' => $this->adminId,
            'lift_reason' => 'Receipt verified; access restored.',
        ]);

        $categories = ['matches', 'tournaments', 'bookings', 'clubs', 'friends', 'platform'];
        foreach ($this->players as $userId) {
            foreach ($categories as $index => $category) {
                $this->put('notification_preferences', [
                    'user_id' => $userId,
                    'category' => $category,
                ], [
                    'in_app' => 1,
                    'email' => in_array($category, ['bookings', 'matches'], true) && $index % 2 === 0 ? 1 : 0,
                    'version' => 1,
                ]);
            }
        }

        $notificationRows = [
            [5001, $this->users['player'], 'matches', 'match_result', 'Match verified', 'Your doubles match result was verified.', '/matches', now()->subHours(5), null],
            [5002, $this->users['player'], 'bookings', 'booking_reminder', 'Upcoming court booking', 'Demo Court 1 is reserved for you tomorrow at 6 PM.', '/bookings', now()->subHours(3), null],
            [5003, $this->users['player2'], 'clubs', 'club_invite', 'Club invitation', 'Demo Pickleball Community invited you to join.', '/clubs', now()->subDay(), now()->subHours(20)],
            [5004, $this->users['player3'], 'tournaments', 'tournament_start', 'Tournament starts soon', 'The Demo Summer Open begins this weekend.', '/tournaments', now()->subHours(8), null],
            [5005, $this->users['organizer'], 'clubs', 'open_play_payment_received', 'New open play payment', 'Maria Santos uploaded a payment receipt for Open Play Night.', '/organizer/open-play', now()->subHours(2), null],
            [5006, $this->users['owner'], 'bookings', 'booking_cancelled', 'Booking cancelled', 'Joshua Reyes cancelled a court reservation.', '/owner/bookings', now()->subHours(6), null],
        ];

        foreach ($notificationRows as [$id, $userId, $category, $type, $title, $body, $link, $createdAt, $readAt]) {
            $this->put('app_notifications', ['id' => 'demo-notif-'.$id], [
                'user_id' => $userId,
                'category' => $category,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'link' => $link,
                'read_at' => $readAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
                'dedupe_key' => 'demo-comprehensive-'.$id,
            ]);
        }

        $privacyDocId = (int) (DB::table('legal_documents')->where('type', 'privacy_policy')->value('id') ?: 1);
        $termsDocId = (int) (DB::table('legal_documents')->where('type', 'terms_and_conditions')->value('id') ?: 2);
        $acceptanceId = 5001;
        foreach ($this->players as $index => $userId) {
            $acceptedAt = now()->subDays(35 - $index);
            $this->put('legal_acceptances', ['id' => $acceptanceId++], [
                'user_id' => $userId,
                'document_id' => $privacyDocId,
                'context' => 'registration',
                'accepted_at' => $acceptedAt,
            ]);
            $this->put('legal_acceptances', ['id' => $acceptanceId++], [
                'user_id' => $userId,
                'document_id' => $termsDocId,
                'context' => 'registration',
                'accepted_at' => $acceptedAt,
            ]);
        }

        $this->put('email_verification_codes', ['id' => 5001], [
            'user_id' => $this->users['player4'],
            'code_hash' => Hash::make('482913'),
            'attempts' => 0,
            'last_sent_at' => now()->subMinutes(15),
            'expires_at' => now()->addMinutes(15),
        ]);
        $this->put('email_verification_codes', ['id' => 5002], [
            'user_id' => $this->users['applicant'],
            'code_hash' => Hash::make('913204'),
            'attempts' => 1,
            'last_sent_at' => now()->subMinutes(40),
            'expires_at' => now()->subMinutes(10),
        ]);

        $this->put('email_delivery_logs', ['id' => 5001], [
            'correlation_id' => 'demo-corr-5001',
            'message_id' => 'demo-msg-5001',
            'recipient' => 'player2@demo.courtflex.test',
            'subject' => 'Welcome to CourtFlex Demo Arena',
            'provider' => 'log',
            'attempt' => 1,
            'status' => 'delivered',
            'failure_category' => null,
            'failure_reason' => null,
            'attempted_at' => now()->subHours(4),
        ]);
        $this->put('email_delivery_logs', ['id' => 5002], [
            'correlation_id' => 'demo-corr-5002',
            'message_id' => 'demo-msg-5002',
            'recipient' => 'invalid-demo@example.test',
            'subject' => 'Booking confirmation',
            'provider' => 'smtp',
            'attempt' => 2,
            'status' => 'failed',
            'failure_category' => 'invalid_recipient',
            'failure_reason' => 'Mailbox does not exist (demo failure record).',
            'attempted_at' => now()->subHours(2),
        ]);

        $this->put('email_dispatches', ['id' => 5001], [
            'dedupe_key' => 'demo-booking-confirmation-5001',
            'user_id' => $this->users['player'],
            'created_at' => now()->subHours(3),
            'updated_at' => now()->subHours(3),
        ]);

        $this->put('owner_signup_codes', ['id' => 5001], [
            'name' => 'Demo Prospective Owner',
            'email' => 'new.owner@demo.courtflex.test',
            'code_hash' => Hash::make('778899'),
            'attempts' => 0,
            'last_sent_at' => now()->subMinutes(20),
            'expires_at' => now()->addMinutes(20),
            'verified_at' => null,
            'used_at' => null,
        ]);
        $this->put('owner_signup_codes', ['id' => 5002], [
            'name' => 'Demo Verified Owner',
            'email' => 'owner3@demo.courtflex.test',
            'code_hash' => Hash::make('112233'),
            'attempts' => 0,
            'last_sent_at' => now()->subDay(),
            'expires_at' => now()->subHours(23),
            'verified_at' => now()->subDay(),
            'used_at' => now()->subDay(),
        ]);

        $this->put('staff_invitations', ['id' => 5001], [
            'tenant_id' => $this->arenaTenantId,
            'email' => 'new.frontdesk@demo.courtflex.test',
            'role_id' => $this->roleId('staff'),
            'invited_by' => $this->users['owner'],
            'token' => 'demo-staff-invite-token-5001',
            'status' => 'pending',
            'expires_at' => now()->addDays(5),
        ]);
        $this->put('staff_invitations', ['id' => 5002], [
            'tenant_id' => $this->secondTenantId,
            'email' => 'new.scorer@demo.courtflex.test',
            'role_id' => $this->roleId('staff'),
            'invited_by' => $this->users['owner2'],
            'token' => 'demo-staff-invite-token-5002',
            'status' => 'expired',
            'expires_at' => now()->subDay(),
        ]);

        $this->put('form_drafts', ['id' => 5001], [
            'user_id' => $this->users['player3'],
            'tenant_id' => $this->arenaTenantId,
            'form_type' => 'booking',
            'draft_data' => $this->json([
                'court_id' => $this->courts['arena1'],
                'date' => now()->addDays(2)->toDateString(),
                'start_time' => '18:00',
                'duration_hours' => 2,
            ]),
        ]);
        $this->put('form_drafts', ['id' => 5002], [
            'user_id' => $this->users['organizer2'],
            'tenant_id' => $this->arenaTenantId,
            'form_type' => 'open_play_session',
            'draft_data' => $this->json([
                'title' => 'Friday Night Social',
                'max_participants' => 16,
                'fee' => 250,
            ]),
        ]);
    }

    /**
     * @return array<string, int|float>
     */
    private function playStatistics(int $index): array
    {
        $matches = 8 + ($index * 2);
        $won = (int) max(2, round($matches * 0.6));
        $lost = $matches - $won;
        $singlesMatches = (int) max(1, intdiv($matches, 3));
        $singlesWins = (int) max(0, intdiv($singlesMatches, 2));
        $doublesMatches = $matches - $singlesMatches;
        $doublesWins = max(0, $won - $singlesWins);
        $rating = 1200.0 + ($index * 22.5);

        return [
            'matches_played' => $matches,
            'matches_won' => $won,
            'matches_lost' => $lost,
            'tournaments_played' => $index % 3,
            'tournaments_won' => $index % 4 === 0 ? 1 : 0,
            'current_rating' => $rating,
            'singles_rating' => $rating - 10,
            'doubles_rating' => $rating + 15,
            'singles_matches' => $singlesMatches,
            'singles_wins' => $singlesWins,
            'singles_losses' => $singlesMatches - $singlesWins,
            'doubles_matches' => $doublesMatches,
            'doubles_wins' => $doublesWins,
            'doubles_losses' => $doublesMatches - $doublesWins,
        ];
    }

    private function seedSubscriptionsAndFinance(): void
    {
        $planId = static function (string $slug): int {
            return (int) (DB::table('subscription_plans')->where('slug', $slug)->value('id') ?: 1);
        };
        $starterId = $planId('starter');
        $professionalId = $planId('professional');
        $planSnapshot = static function (int $planId): array {
            $plan = (array) DB::table('subscription_plans')->where('id', $planId)->first();

            return [
                'name' => (string) $plan['name'],
                'price' => (float) $plan['price'],
                'yearly_price' => $plan['yearly_price'] !== null ? (float) $plan['yearly_price'] : null,
                'max_courts' => (int) $plan['max_courts'],
                'max_staff' => (int) $plan['max_staff'],
                'features' => (array) json_decode((string) $plan['features'], true),
            ];
        };

        $this->put('tenant_subscriptions', ['id' => 5001], [
            'tenant_id' => $this->arenaTenantId,
            'subscription_plan_id' => $professionalId,
            'status' => 'active',
            'starts_at' => now()->subDays(60),
            'current_period_start' => now()->subDays(10),
            'current_period_end' => now()->addDays(20),
            'billing_interval' => 'month',
            'plan_snapshot' => $this->json($planSnapshot($professionalId)),
        ]);
        $this->put('tenant_subscriptions', ['id' => 5002], [
            'tenant_id' => $this->secondTenantId,
            'subscription_plan_id' => $starterId,
            'status' => 'active',
            'starts_at' => now()->subDays(30),
            'current_period_start' => now()->subDays(10),
            'current_period_end' => now()->addDays(20),
            'billing_interval' => 'month',
            'plan_snapshot' => $this->json($planSnapshot($starterId)),
        ]);
        $this->put('tenants', ['id' => $this->arenaTenantId], ['subscription_plan_id' => $professionalId]);
        $this->put('tenants', ['id' => $this->secondTenantId], ['subscription_plan_id' => $starterId]);

        $invoiceRows = [
            [5001, 5001, 'INV-DEMO-5001', 2999.00, 'paid', now()->subDays(40), now()->subDays(40), 'gcash', 'DEMO-GCASH-8871', 'month', null],
            [5002, 5001, 'INV-DEMO-5002', 2999.00, 'paid', now()->subDays(10), now()->subDays(10), 'gcash', 'DEMO-GCASH-9023', 'month', null],
            [5003, 5001, 'INV-DEMO-5003', 2999.00, 'pending', now()->addDays(20), null, null, null, 'month', null],
            [5004, 5002, 'INV-DEMO-5004', 1499.00, 'paid', now()->subDays(30), now()->subDays(30), 'cash', 'DEMO-CASH-1145', 'month', null],
            [5005, 5002, 'INV-DEMO-5005', 1499.00, 'overdue', now()->subDays(5), null, null, null, 'month', null],
            [5006, 5002, 'INV-DEMO-5006', 1499.00, 'voided', now()->addDays(20), null, null, null, 'month', 'Duplicate invoice for demo purposes.'],
        ];
        foreach ($invoiceRows as [$id, $subscriptionId, $number, $amount, $status, $dueAt, $paidAt, $method, $reference, $interval, $voidReason]) {
            $this->put('subscription_invoices', ['id' => $id], [
                'tenant_id' => $subscriptionId === 5002 ? $this->secondTenantId : $this->arenaTenantId,
                'tenant_subscription_id' => $subscriptionId,
                'invoice_number' => $number,
                'amount' => $amount,
                'status' => $status,
                'due_at' => $dueAt,
                'paid_at' => $paidAt,
                'payment_method' => $method,
                'payment_reference' => $reference,
                'billing_interval' => $interval,
                'void_reason' => $voidReason,
            ]);
        }

        $tenantPaymentMethods = [
            [5001, $this->arenaTenantId, 'Arena GCash', 'gcash', 'CourtFlex Demo Arena', '0917-000-0001', 'Send to the number above and upload the receipt.', null, 1, 1],
            [5002, $this->arenaTenantId, 'Arena Maya', 'maya', 'CourtFlex Demo Arena', '0918-000-0001', 'Maya transfer with booking reference.', null, 1, 2],
            [5003, $this->secondTenantId, 'Club Cash', 'cash', null, null, 'Pay at the front desk before your slot.', null, 1, 1],
            [5004, $this->secondTenantId, 'Club QRPh', 'qrph', 'Court Club Cebu', 'CC-QR-DEMO', 'Scan the venue QR poster.', '/images/demo/club-qrph.png', 1, 2],
            [5005, $this->secondTenantId, 'Club Bank Transfer', 'bank_transfer', 'Court Club Cebu', '1234-5678-90', 'BPI savings account. Use your booking reference.', null, 1, 3],
        ];
        foreach ($tenantPaymentMethods as [$id, $tenantId, $name, $type, $accountName, $accountNumber, $instructions, $qrImage, $isActive, $sortOrder]) {
            $this->put('tenant_payment_methods', ['id' => $id], [
                'tenant_id' => $tenantId,
                'name' => $name,
                'type' => $type,
                'account_name' => $accountName,
                'account_number' => $accountNumber,
                'instructions' => $instructions,
                'qr_image' => $qrImage,
                'is_active' => $isActive,
                'sort_order' => $sortOrder,
            ]);
        }

        $userPaymentMethods = [
            [5001, $this->users['player'], 'gcash', ['label' => 'My GCash', 'masked_number' => '0917****0100'], 1],
            [5002, $this->users['player'], 'maya', ['label' => 'Maya wallet', 'masked_number' => '0918****0100'], 0],
            [5003, $this->users['player2'], 'gcash', ['label' => 'Maria GCash', 'masked_number' => '0917****0101'], 1],
            [5004, $this->users['player3'], 'bank_transfer', ['label' => 'BPI savings', 'masked_number' => '****9012'], 1],
            [5005, $this->users['owner'], 'cash', ['label' => 'Front desk cash'], 1],
            [5006, $this->users['organizer'], 'gcash', ['label' => 'Organizer GCash', 'masked_number' => '0917****0400'], 1],
        ];
        foreach ($userPaymentMethods as [$id, $userId, $type, $details, $isDefault]) {
            $this->put('payment_methods', ['id' => $id], [
                'user_id' => $userId,
                'type' => $type,
                'details' => $this->json($details),
                'is_default' => $isDefault,
            ]);
        }

        $paymentRows = [
            [5001, $this->arenaTenantId, $this->users['player2'], 500.00, 'gcash', 'DEMO-TX-5001', 'verified', '/payments/proof/demo-5001.jpg', $this->users['player2'], $this->users['frontdesk'], 'demo-pay-5001'],
            [5002, $this->arenaTenantId, $this->users['player3'], 400.00, 'gcash', 'DEMO-TX-5002', 'verified', '/payments/proof/demo-5002.jpg', $this->users['player3'], $this->users['frontdesk'], 'demo-pay-5002'],
            [5003, $this->arenaTenantId, $this->users['player4'], 350.00, 'cash', 'DEMO-TX-5003', 'rejected', null, $this->users['player4'], $this->users['frontdesk'], 'demo-pay-5003'],
            [5004, $this->arenaTenantId, $this->users['player5'], 450.00, 'bank_transfer', 'DEMO-TX-5004', 'pending', '/payments/proof/demo-5004.jpg', $this->users['player5'], $this->users['frontdesk'], 'demo-pay-5004'],
            [5005, $this->arenaTenantId, $this->users['player6'], 400.00, 'maya', 'DEMO-TX-5005', 'verified', null, $this->users['player6'], $this->users['owner'], 'demo-pay-5005'],
            [5006, $this->arenaTenantId, $this->users['player7'], 500.00, 'qrph', 'DEMO-TX-5006', 'failed', null, $this->users['player7'], $this->users['frontdesk'], 'demo-pay-5006'],
            [5007, $this->secondTenantId, $this->users['player8'], 350.00, 'cash', 'DEMO-TX-5007', 'verified', null, $this->users['player8'], $this->users['owner2'], 'demo-pay-5007'],
            [5008, $this->secondTenantId, $this->users['player'], 300.00, 'gcash', 'DEMO-TX-5008', 'pending', '/payments/proof/demo-5008.jpg', $this->users['player'], $this->users['owner2'], 'demo-pay-5008'],
            [5009, $this->arenaTenantId, $this->users['player2'], 800.00, 'gcash', 'DEMO-TX-5009', 'verified', null, $this->users['player2'], $this->users['owner'], 'demo-pay-5009'],
            [5010, $this->secondTenantId, $this->users['player5'], 250.00, 'qrph', 'DEMO-TX-5010', 'rejected', '/payments/proof/demo-5010.jpg', $this->users['player5'], $this->users['owner2'], 'demo-pay-5010'],
        ];
        foreach ($paymentRows as [$id, $tenantId, $userId, $amount, $method, $reference, $status, $proof, $payerId, $recordedBy, $idempotencyKey]) {
            $this->put('payments', ['id' => $id], [
                'tenant_id' => $tenantId,
                'booking_id' => null,
                'user_id' => $userId,
                'amount' => $amount,
                'currency' => 'PHP',
                'payment_method' => $method,
                'transaction_reference' => $reference,
                'status' => $status,
                'proof_attachment' => $proof,
                'payer_id' => $payerId,
                'recorded_by' => $recordedBy,
                'idempotency_key' => $idempotencyKey,
            ]);
        }

        $verificationRows = [
            [5001, 5001, $this->users['frontdesk'], 'approved', 'Receipt matches the GCash reference.', now()->subDays(2)],
            [5002, 5002, $this->users['frontdesk'], 'approved', 'Verified against the venue cash log.', now()->subDays(2)],
            [5003, 5003, $this->users['frontdesk'], 'rejected', 'No matching cash entry for this amount.', now()->subDays(1)],
            [5004, 5005, $this->users['owner'], 'approved', 'Maya receipt confirmed.', now()->subDays(3)],
        ];
        foreach ($verificationRows as [$id, $paymentId, $verifiedBy, $status, $notes, $verifiedAt]) {
            $this->put('payment_verifications', ['id' => $id], [
                'payment_id' => $paymentId,
                'verified_by' => $verifiedBy,
                'status' => $status,
                'notes' => $notes,
                'verified_at' => $verifiedAt,
            ]);
        }

        $refundRows = [
            [5001, 5003, $this->users['owner'], 350.00, 'Rejected payment reversed for demo records.', 'demo-refund-5001'],
            [5002, 5010, $this->users['owner2'], 250.00, 'Duplicate QRPh charge refunded.', 'demo-refund-5002'],
        ];
        foreach ($refundRows as [$id, $paymentId, $processedBy, $amount, $reason, $idempotencyKey]) {
            $this->put('refunds', ['id' => $id], [
                'payment_id' => $paymentId,
                'processed_by' => $processedBy,
                'amount' => $amount,
                'reason' => $reason,
                'status' => 'completed',
                'adjustment_type' => 'refund',
                'idempotency_key' => $idempotencyKey,
            ]);
        }
    }

    private function seedClubs(): void
    {
        $this->put('clubs', ['slug' => 'demo-pickleball-community'], [
            'tagline' => 'Weekly mixers, ladders, and leagues for demo players.',
            'city' => 'Taguig',
            'province' => 'Metro Manila',
            'cover' => '/images/demo/community-cover.jpg',
            'logo' => '/images/demo/community-logo.png',
            'rules' => 'Respect the queue, call your own lines, and post scores after every match.',
            'waiver' => 'I acknowledge the risks of playing pickleball and release the club from liability.',
            'contact_email' => 'community@demo.courtflex.test',
            'contact_phone' => '+63 917 000 0400',
            'join_policy' => 'open',
            'cancellation_hours' => 12,
            'payment_options' => $this->json(['gcash', 'cash']),
            'version' => 1,
        ]);
        $this->clubs['community'] = (int) DB::table('clubs')->where('slug', 'demo-pickleball-community')->value('id');

        $this->put('clubs', ['id' => 5001], [
            'tenant_id' => $this->secondTenantId,
            'creator_id' => $this->users['owner2'],
            'name' => 'Court Club Cebu Players',
            'slug' => 'demo-court-club-players',
            'description' => 'Member club for the Cebu venue with weekly ladders and discounted sessions.',
            'privacy' => 'public',
            'max_members' => 80,
            'tagline' => 'Ladder nights every Tuesday and Thursday.',
            'city' => 'Cebu City',
            'province' => 'Cebu',
            'cover' => '/images/demo/venue-club-cover.jpg',
            'logo' => '/images/demo/venue-club-logo.png',
            'status' => 'active',
            'home_venue_id' => $this->secondTenantId,
            'rules' => 'Members only after 6 PM on weekdays.',
            'waiver' => 'Members must sign the annual venue waiver.',
            'contact_email' => 'players@demo.courtflex.test',
            'contact_phone' => '+63 917 000 0002',
            'join_policy' => 'approval',
            'cancellation_hours' => 6,
            'payment_options' => $this->json(['cash', 'qrph']),
            'version' => 1,
        ]);
        $this->clubs['venue'] = 5001;

        $this->put('club_membership_plans', ['id' => 5001], [
            'club_id' => $this->clubs['community'],
            'name' => 'Standard Monthly',
            'description' => 'Unlimited mixer access and 10% off open play fees.',
            'price' => 800,
            'currency' => 'PHP',
            'duration_days' => 30,
            'session_discount_percent' => 10,
            'perks' => $this->json(['priority queue', 'club ladder entry', '10% session discount']),
            'recommended' => 1,
            'is_active' => 1,
        ]);
        $this->put('club_membership_plans', ['id' => 5002], [
            'club_id' => $this->clubs['community'],
            'name' => 'Annual Supporter',
            'description' => 'Full-year membership with tournament fee discounts.',
            'price' => 8000,
            'currency' => 'PHP',
            'duration_days' => 365,
            'session_discount_percent' => 15,
            'perks' => $this->json(['priority queue', 'free mixer entry', 'tournament fee discount', 'club shirt']),
            'recommended' => 0,
            'is_active' => 1,
        ]);
        $this->put('club_membership_plans', ['id' => 5003], [
            'club_id' => $this->clubs['venue'],
            'name' => 'Cebu Player Pass',
            'description' => 'Monthly court credit and 5% off sessions.',
            'price' => 600,
            'currency' => 'PHP',
            'duration_days' => 30,
            'session_discount_percent' => 5,
            'perks' => $this->json(['court credit', 'member sessions']),
            'recommended' => 0,
            'is_active' => 1,
        ]);
        $this->put('club_membership_plans', ['id' => 5004], [
            'club_id' => $this->clubs['venue'],
            'name' => 'Weekend Warrior',
            'description' => 'Quarterly pass focused on weekend ladders.',
            'price' => 2500,
            'currency' => 'PHP',
            'duration_days' => 90,
            'session_discount_percent' => 8,
            'perks' => $this->json(['weekend priority', 'ladder seeding boost']),
            'recommended' => 1,
            'is_active' => 1,
        ]);

        // The organizer already has an owner row in the community club (from
        // DemoUsersSeeder) — enrich it without creating a duplicate.
        $this->put('club_members', [
            'club_id' => $this->clubs['community'],
            'user_id' => $this->users['organizer'],
        ], [
            'joined_at' => now()->subDays(120),
            'plan_id' => 5002,
            'starts_at' => now()->subDays(30),
            'expires_at' => now()->addDays(335),
        ]);

        $communityMembers = [
            [5001, $this->users['player'], 'member', now()->subDays(45), 5001, now()->subDays(15), now()->addDays(15)],
            [5002, $this->users['player2'], 'member', now()->subDays(40), 5001, now()->subDays(10), now()->addDays(20)],
            [5003, $this->users['player3'], 'member', now()->subDays(38), null, null, null],
            [5004, $this->users['player4'], 'member', now()->subDays(30), null, null, null],
            [5005, $this->users['player5'], 'member', now()->subDays(28), 5001, now()->subDays(28), now()->addDays(2)],
            [5006, $this->users['player6'], 'member', now()->subDays(21), null, null, null],
            [5007, $this->users['player7'], 'member', now()->subDays(14), null, null, null],
        ];
        foreach ($communityMembers as [$id, $userId, $role, $joinedAt, $planId, $startsAt, $expiresAt]) {
            $this->put('club_members', ['id' => $id], [
                'club_id' => $this->clubs['community'],
                'user_id' => $userId,
                'role' => $role,
                'status' => 'active',
                'joined_at' => $joinedAt,
                'plan_id' => $planId,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
                'dues_due' => $planId !== null && $id === 5005 ? 1 : 0,
            ]);
        }

        $this->put('club_members', ['id' => 5008], [
            'club_id' => $this->clubs['community'],
            'user_id' => $this->users['player8'],
            'role' => 'member',
            'status' => 'pending',
            'requested_at' => now()->subDays(2),
            'application' => $this->json([
                'skill_level' => 'intermediate',
                'reason' => 'Moved to Taguig last month and looking for regular games.',
            ]),
        ]);

        $venueMembers = [
            [5009, $this->users['player'], 'member', now()->subDays(20)],
            [5010, $this->users['player2'], 'member', now()->subDays(18)],
            [5011, $this->users['player3'], 'member', now()->subDays(9)],
            [5012, $this->users['owner2'], 'owner', now()->subDays(60)],
        ];
        foreach ($venueMembers as [$id, $userId, $role, $joinedAt]) {
            $this->put('club_members', ['id' => $id], [
                'club_id' => $this->clubs['venue'],
                'user_id' => $userId,
                'role' => $role,
                'status' => 'active',
                'joined_at' => $joinedAt,
            ]);
        }

        $this->put('club_invitations', ['id' => 5001], [
            'club_id' => $this->clubs['community'],
            'invited_user_id' => null,
            'invited_email' => 'friend.mixdoubles@demo.courtflex.test',
            'invited_by' => $this->users['organizer'],
            'token' => 'demo-club-invite-5001',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);
        $this->put('club_invitations', ['id' => 5002], [
            'club_id' => $this->clubs['venue'],
            'invited_user_id' => $this->users['player5'],
            'invited_email' => 'player5@demo.courtflex.test',
            'invited_by' => $this->users['owner2'],
            'token' => 'demo-club-invite-5002',
            'status' => 'pending',
            'expires_at' => now()->addDays(5),
        ]);

        $memberEvents = [
            [5001, 5001, 'joined', $this->users['organizer'], null, now()->subDays(45)],
            [5002, 5002, 'joined', $this->users['organizer'], null, now()->subDays(40)],
            [5003, 5008, 'applied', $this->users['player8'], null, now()->subDays(2)],
            [5004, 5001, 'dues_paid', $this->users['organizer'], 'Membership dues received via GCash.', now()->subDays(15)],
        ];
        foreach ($memberEvents as [$id, $clubMemberId, $eventType, $actorId, $reason, $occurredAt]) {
            $this->put('club_member_events', ['id' => $id], [
                'club_member_id' => $clubMemberId,
                'event_type' => $eventType,
                'actor_id' => $actorId,
                'reason' => $reason,
                'occurred_at' => $occurredAt,
            ]);
        }

        $membershipPayments = [
            [5001, $this->clubs['community'], 5001, $this->users['player'], 800.00, 'gcash', 'DEMO-CMP-5001', $this->users['organizer'], 'Standard Monthly dues', now()->subDays(15)],
            [5002, $this->clubs['community'], 5002, $this->users['player2'], 800.00, 'gcash', 'DEMO-CMP-5002', $this->users['organizer'], 'Standard Monthly dues', now()->subDays(10)],
            [5003, $this->clubs['community'], 5005, $this->users['player5'], 8000.00, 'bank_transfer', 'DEMO-CMP-5003', $this->users['organizer'], 'Annual Supporter dues', now()->subDays(28)],
            [5004, $this->clubs['venue'], 5009, $this->users['player'], 600.00, 'cash', 'DEMO-CMP-5004', $this->users['owner2'], 'Cebu Player Pass', now()->subDays(20)],
            [5005, $this->clubs['venue'], 5010, $this->users['player2'], 600.00, 'qrph', 'DEMO-CMP-5005', $this->users['owner2'], 'Cebu Player Pass', now()->subDays(18)],
            [5006, $this->clubs['venue'], 5011, $this->users['player3'], 2500.00, 'cash', 'DEMO-CMP-5006', $this->users['owner2'], 'Weekend Warrior pass', now()->subDays(9)],
        ];
        foreach ($membershipPayments as [$id, $clubId, $clubMemberId, $payerId, $amount, $method, $reference, $receivedBy, $description, $receivedAt]) {
            $this->put('club_membership_payments', ['id' => $id], [
                'club_id' => $clubId,
                'club_member_id' => $clubMemberId,
                'payer_id' => $payerId,
                'amount' => $amount,
                'method' => $method,
                'reference_number' => $reference,
                'received_by' => $receivedBy,
                'received_at' => $receivedAt,
                'description' => $description,
            ]);
        }
    }

    private function seedTournaments(): void
    {
        $game = static fn (int $bestOf = 3): array => [
            'target' => 11,
            'win_by' => 2,
            'best_of' => $bestOf,
            'scoring' => 'side_out',
        ];

        $this->put('tournaments', ['id' => 5001], [
            'tenant_id' => $this->arenaTenantId,
            'venue_id' => $this->arenaTenantId,
            'host_type' => 'venue',
            'host_id' => $this->arenaTenantId,
            'organizer_id' => $this->users['organizer'],
            'name' => 'Demo Summer Open',
            'slug' => 'demo-summer-open',
            'description' => 'Completed doubles bracket used to demo champion podiums and verified results.',
            'format' => 'single_elimination',
            'match_type' => 'doubles',
            'court_ids' => $this->json([$this->courts['arena1'], $this->courts['arena2']]),
            'game' => $this->json($game(3)),
            'starts_at' => now()->subDays(10)->setTime(9, 0),
            'ends_at' => now()->subDays(10)->setTime(18, 0),
            'registration_deadline' => now()->subDays(12),
            'entry_fee' => 600,
            'max_teams' => 16,
            'capacity' => 16,
            'pools' => null,
            'status' => 'completed',
            'visibility' => 'public',
            'share_token' => 'demo-tok-summer-open',
            'published_at' => now()->subDays(20),
            'seeding_mode' => 'rating',
            'version' => 1,
        ]);
        $this->put('tournaments', ['id' => 5002], [
            'tenant_id' => $this->secondTenantId,
            'venue_id' => $this->secondTenantId,
            'host_type' => 'venue',
            'host_id' => $this->secondTenantId,
            'organizer_id' => $this->users['organizer2'],
            'name' => 'Cebu Community Cup',
            'slug' => 'demo-cebu-community-cup',
            'description' => 'Registration-open round robin with singles and family doubles categories.',
            'format' => 'round_robin',
            'match_type' => 'doubles',
            'court_ids' => $this->json([$this->courts['club1'], $this->courts['club2']]),
            'game' => $this->json($game(1)),
            'starts_at' => now()->addDays(6)->setTime(10, 0),
            'ends_at' => now()->addDays(6)->setTime(17, 0),
            'registration_deadline' => now()->addDays(4),
            'entry_fee' => 400,
            'max_teams' => 12,
            'capacity' => 12,
            'pools' => 2,
            'status' => 'registration',
            'visibility' => 'public',
            'share_token' => 'demo-tok-cebu-cup',
            'published_at' => now()->subDays(4),
            'seeding_mode' => 'random',
            'version' => 1,
        ]);
        $this->put('tournaments', ['id' => 5003], [
            'tenant_id' => $this->arenaTenantId,
            'venue_id' => $this->arenaTenantId,
            'host_type' => 'venue',
            'host_id' => $this->arenaTenantId,
            'organizer_id' => $this->users['organizer'],
            'name' => 'Arena Winter League',
            'slug' => 'demo-arena-winter-league',
            'description' => 'Upcoming pool-to-knockout league seeded by player ratings.',
            'format' => 'pool_knockout',
            'match_type' => 'doubles',
            'court_ids' => $this->json([$this->courts['arena1'], $this->courts['arena2']]),
            'game' => $this->json($game(3)),
            'starts_at' => now()->addDays(14)->setTime(9, 0),
            'ends_at' => now()->addDays(15)->setTime(18, 0),
            'registration_deadline' => now()->addDays(10),
            'entry_fee' => 800,
            'max_teams' => 16,
            'capacity' => 16,
            'pools' => 4,
            'status' => 'upcoming',
            'visibility' => 'public',
            'share_token' => 'demo-tok-winter-league',
            'published_at' => now()->subDays(2),
            'seeding_mode' => 'rating',
            'version' => 1,
        ]);

        $this->put('tournament_categories', ['id' => 5001], [
            'tournament_id' => 5001,
            'name' => 'Open Doubles',
            'division' => 'open',
            'skill_level' => 'advanced',
        ]);
        $this->put('tournament_categories', ['id' => 5002], [
            'tournament_id' => 5001,
            'name' => 'Novice Doubles',
            'division' => 'novice',
            'skill_level' => 'beginner',
        ]);
        $this->put('tournament_categories', ['id' => 5003], [
            'tournament_id' => 5002,
            'name' => 'Community Singles',
            'division' => 'open',
            'skill_level' => 'intermediate',
        ]);
        $this->put('tournament_categories', ['id' => 5004], [
            'tournament_id' => 5002,
            'name' => 'Family Doubles',
            'division' => 'open',
            'skill_level' => 'all',
        ]);
        $this->put('tournament_categories', ['id' => 5005], [
            'tournament_id' => 5003,
            'name' => 'Winter Open Doubles',
            'division' => 'open',
            'skill_level' => 'advanced',
        ]);

        $participantRating = static function (int $userId): float {
            return (float) (DB::table('player_statistics')->where('user_id', $userId)->value('current_rating') ?? 1200);
        };
        $participant = function (int $id, int $tournamentId, int $categoryId, ?int $userId, ?int $partnerId, ?string $teamName, ?int $seed, ?int $clubId, string $paymentStatus, float $feeDue, string $method = 'gcash') use ($participantRating): void {
            $this->put('tournament_participants', ['id' => $id], [
                'tournament_id' => $tournamentId,
                'tournament_category_id' => $categoryId,
                'user_id' => $userId,
                'partner_id' => $partnerId,
                'team_name' => $teamName,
                'seed' => $seed,
                'status' => 'registered',
                'rating' => $userId !== null ? $participantRating($userId) : null,
                'club_id' => $clubId,
                'payment_method' => $paymentStatus === 'none' ? null : $method,
                'payment_reference' => $paymentStatus === 'none' ? null : sprintf('DEMO-TP-%04d', $id),
                'payment_status' => $paymentStatus,
                'fee_due' => $feeDue,
            ]);
        };

        $participant(5001, 5001, 5001, $this->users['player'], $this->users['player2'], 'Demo Aces', 1, $this->clubs['community'], 'paid', 600);
        $participant(5002, 5001, 5001, $this->users['player3'], $this->users['player4'], 'Rally Twins', 2, $this->clubs['community'], 'paid', 600);
        $participant(5003, 5001, 5001, $this->users['player5'], $this->users['player6'], 'Smash Bros', 3, $this->clubs['community'], 'paid', 600);
        $participant(5004, 5001, 5001, $this->users['player7'], $this->users['player8'], 'Dink Squad', 4, $this->clubs['community'], 'paid', 600);
        $participant(5005, 5001, 5002, $this->users['manager'], $this->users['frontdesk'], 'Front Desk Duo', 1, null, 'paid', 600);
        $participant(5006, 5001, 5002, $this->users['scorer'], $this->users['organizer2'], 'Score Keepers', 2, null, 'paid', 600);
        $participant(5007, 5001, 5002, $this->users['owner'], $this->users['applicant'], 'Venue Crew', 3, null, 'refunded', 600, 'cash');
        $participant(5008, 5002, 5003, $this->users['player'], null, null, 1, $this->clubs['community'], 'paid', 400);
        $participant(5009, 5002, 5003, $this->users['player3'], null, null, 2, $this->clubs['community'], 'paid', 400);
        $participant(5010, 5002, 5003, $this->users['player5'], null, null, 3, $this->clubs['community'], 'pending', 400);
        $participant(5011, 5002, 5004, $this->users['player2'], $this->users['player4'], 'Family One', 1, $this->clubs['community'], 'pending', 400, 'cash');
        $participant(5012, 5002, 5004, $this->users['player6'], $this->users['player8'], 'Family Two', 2, $this->clubs['community'], 'none', 400);
        $participant(5013, 5003, 5005, $this->users['player'], $this->users['player2'], 'Demo Aces', 1, $this->clubs['community'], 'none', 800);
        $participant(5014, 5003, 5005, $this->users['player3'], $this->users['player5'], 'Rally Twins', 2, $this->clubs['community'], 'none', 800);
        $participant(5015, 5003, 5005, $this->users['player4'], $this->users['player6'], 'Cebu Visitors', 3, $this->clubs['venue'], 'none', 800);
        $participant(5016, 5003, 5005, $this->users['player7'], $this->users['player8'], 'Dink Squad', 4, $this->clubs['community'], 'none', 800);

        $this->put('tournaments', ['id' => 5001], [
            'champion_participant_id' => 5001,
            'runner_up_participant_id' => 5002,
            'third_place_participant_id' => 5003,
        ]);

        $this->put('tournament_brackets', ['id' => 5001], [
            'tournament_id' => 5001,
            'tournament_category_id' => 5001,
            'bracket_data' => $this->json([
                'rounds' => [
                    ['name' => 'Semifinals', 'matches' => [['a' => 5001, 'b' => 5004], ['a' => 5002, 'b' => 5003]]],
                    ['name' => 'Finals', 'matches' => [['a' => 5001, 'b' => 5002]]],
                ],
                'podium' => ['champion' => 5001, 'runner_up' => 5002, 'third' => 5003],
            ]),
        ]);
        $this->put('tournament_brackets', ['id' => 5002], [
            'tournament_id' => 5002,
            'tournament_category_id' => 5003,
            'bracket_data' => $this->json([
                'type' => 'round_robin',
                'pools' => [['name' => 'Pool A', 'entries' => [5008, 5009, 5010]]],
            ]),
        ]);

        $tournamentMatch = function (int $id, int $tournamentId, int $categoryId, int $round, int $matchNumber, ?int $p1, ?int $p2, ?int $winner, ?string $score, string $status, ?int $courtId, ?string $roundName, ?string $scheduledAt): void {
            $this->put('tournament_matches', ['id' => $id], [
                'tournament_id' => $tournamentId,
                'tournament_category_id' => $categoryId,
                'court_id' => $courtId,
                'round_number' => $round,
                'match_number' => $matchNumber,
                'participant1_id' => $p1,
                'participant2_id' => $p2,
                'winner_id' => $winner,
                'score' => $score,
                'status' => $status,
                'scheduled_at' => $scheduledAt,
                'stage' => 'knockout',
                'version' => 1,
                'bracket_side' => 'winners',
                'round_name' => $roundName,
            ]);
        };

        $tournamentMatch(5001, 5001, 5001, 1, 1, 5001, 5004, 5001, '11-7, 11-5', 'completed', $this->courts['arena1'], 'Semifinals', now()->subDays(10)->setTime(9, 30)->toDateTimeString());
        $tournamentMatch(5002, 5001, 5001, 1, 2, 5002, 5003, 5002, '11-9, 9-11, 11-6', 'completed', $this->courts['arena2'], 'Semifinals', now()->subDays(10)->setTime(10, 30)->toDateTimeString());
        $tournamentMatch(5003, 5001, 5001, 2, 1, 5001, 5002, 5001, '11-8, 11-6', 'completed', $this->courts['arena1'], 'Finals', now()->subDays(10)->setTime(15, 0)->toDateTimeString());
        $tournamentMatch(5004, 5001, 5001, 2, 2, 5003, 5004, 5003, '11-10, 8-11, 11-9', 'completed', $this->courts['arena2'], 'Third Place', now()->subDays(10)->setTime(15, 0)->toDateTimeString());
        $tournamentMatch(5005, 5002, 5003, 1, 1, 5008, 5009, null, null, 'scheduled', $this->courts['club1'], 'Round Robin', now()->addDays(6)->setTime(10, 0)->toDateTimeString());
        $tournamentMatch(5006, 5002, 5003, 1, 2, 5009, 5010, null, null, 'scheduled', $this->courts['club1'], 'Round Robin', now()->addDays(6)->setTime(11, 0)->toDateTimeString());
        $tournamentMatch(5007, 5002, 5003, 1, 3, 5008, 5010, null, null, 'scheduled', $this->courts['club2'], 'Round Robin', now()->addDays(6)->setTime(12, 0)->toDateTimeString());
        $tournamentMatch(5008, 5002, 5004, 1, 1, 5011, 5012, null, null, 'scheduled', $this->courts['club2'], 'Round Robin', now()->addDays(6)->setTime(13, 0)->toDateTimeString());
        $tournamentMatch(5009, 5003, 5005, 1, 1, 5013, 5016, null, null, 'scheduled', $this->courts['arena1'], 'Pool A', now()->addDays(14)->setTime(9, 0)->toDateTimeString());
        $tournamentMatch(5010, 5003, 5005, 1, 2, 5014, 5015, null, null, 'scheduled', $this->courts['arena1'], 'Pool A', now()->addDays(14)->setTime(10, 0)->toDateTimeString());

        $feePayment = function (int $id, int $tournamentId, int $participantId, int $payerId, float $amount, string $method, int $receivedBy, string $receivedAt): void {
            $this->put('tournament_fee_payments', ['id' => $id], [
                'tournament_id' => $tournamentId,
                'tournament_participant_id' => $participantId,
                'payer_id' => $payerId,
                'beneficiary_type' => 'venue',
                'beneficiary_id' => $tournamentId === 5002 ? $this->secondTenantId : $this->arenaTenantId,
                'amount' => $amount,
                'currency' => 'PHP',
                'method' => $method,
                'status' => 'confirmed',
                'reference_number' => sprintf('DEMO-TFP-%04d', $id),
                'received_by' => $receivedBy,
                'received_at' => $receivedAt,
                'idempotency_key' => sprintf('demo-tfp-%04d', $id),
            ]);
        };

        $feePayment(5001, 5001, 5001, $this->users['player'], 600, 'gcash', $this->users['organizer'], now()->subDays(13)->toDateTimeString());
        $feePayment(5002, 5001, 5002, $this->users['player3'], 600, 'gcash', $this->users['organizer'], now()->subDays(13)->toDateTimeString());
        $feePayment(5003, 5001, 5003, $this->users['player5'], 600, 'maya', $this->users['organizer'], now()->subDays(12)->toDateTimeString());
        $feePayment(5004, 5001, 5004, $this->users['player7'], 600, 'gcash', $this->users['organizer'], now()->subDays(12)->toDateTimeString());
        $feePayment(5005, 5001, 5005, $this->users['manager'], 600, 'cash', $this->users['organizer'], now()->subDays(11)->toDateTimeString());
        $feePayment(5006, 5001, 5006, $this->users['scorer'], 600, 'cash', $this->users['organizer'], now()->subDays(11)->toDateTimeString());
        $feePayment(5007, 5001, 5007, $this->users['owner'], 600, 'cash', $this->users['organizer'], now()->subDays(11)->toDateTimeString());
        $feePayment(5008, 5002, 5008, $this->users['player'], 400, 'gcash', $this->users['organizer2'], now()->subDays(3)->toDateTimeString());

        $this->put('tournament_fee_refunds', ['id' => 5001], [
            'tournament_fee_payment_id' => 5007,
            'amount' => 600,
            'reason' => 'Novice pair withdrew before the bracket was drawn.',
            'refunded_by' => $this->users['organizer'],
            'idempotency_key' => 'demo-tfr-5001',
        ]);
    }

    private function seedOpenPlay(): void
    {
        $sessionConfig = [
            'settings' => ['check_in_minutes' => 30, 'allow_waitlist' => true, 'allow_guests' => false],
            'scoring_config' => ['target' => 11, 'win_by' => 2],
            'queue_config' => ['rest_minutes' => 5, 'max_consecutive_games' => 3],
        ];

        $this->put('open_play_sessions', ['id' => 5001], [
            'tenant_id' => $this->arenaTenantId,
            'court_id' => $this->courts['arena1'],
            'organizer_type' => 'venue',
            'organizer_id' => $this->users['owner'],
            'host_id' => $this->users['owner'],
            'title' => 'Weekend Open Play',
            'description' => 'Completed demo session with generated teams, matches, and a qualification snapshot.',
            'starts_at' => now()->subDays(7)->setTime(9, 0),
            'ends_at' => now()->subDays(7)->setTime(12, 0),
            'registration_deadline' => now()->subDays(8),
            'max_participants' => 12,
            'fee' => 200,
            'member_fee' => 150,
            'session_type' => 'open_play',
            'skill_level' => 'all',
            'skill_level_min' => 2.0,
            'skill_level_max' => 5.0,
            'status' => 'completed',
            'court_fee' => 0,
            'queue_version' => 3,
            'slug' => 'demo-open-play-weekend',
            'match_format' => 'random',
            'play_mode' => 'doubles',
            'visibility' => 'public',
            'share_token' => 'demo-op-share-1',
            'published_at' => now()->subDays(9),
            'settings' => $this->json($sessionConfig['settings']),
            'scoring_config' => $this->json($sessionConfig['scoring_config']),
            'queue_config' => $this->json($sessionConfig['queue_config']),
            'progression_config' => $this->json(['qualify_count' => 2, 'playoff_rounds' => 1]),
            'progression_state' => $this->json(['stage' => 'completed', 'completed_rounds' => 2]),
            'team_mode' => 'ad_hoc',
            'rounds_planned' => 2,
            'round_count' => 2,
            'current_round' => 2,
            'require_score_verification' => 1,
            'started_at' => now()->subDays(7)->setTime(9, 15),
            'completed_at' => now()->subDays(7)->setTime(11, 50),
            'automation_mode' => 'full_auto',
            'competition_stage' => 'completed',
            'min_qualifying_games' => 2,
            'max_qualifying_games' => 4,
            'max_consecutive_games' => 3,
            'min_rest_minutes' => 5,
            'is_ranked' => 1,
            'dupr_enabled' => 1,
            'version' => 3,
        ]);
        $this->put('open_play_sessions', ['id' => 5002], [
            'tenant_id' => $this->arenaTenantId,
            'court_id' => $this->courts['arena2'],
            'organizer_type' => 'venue',
            'organizer_id' => $this->users['owner'],
            'host_id' => $this->users['owner'],
            'title' => 'Friday Night Dinks',
            'description' => 'Live demo session with matches in progress and a queued next game.',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(2),
            'registration_deadline' => now()->subDays(1),
            'max_participants' => 16,
            'fee' => 250,
            'member_fee' => 200,
            'session_type' => 'open_play',
            'skill_level' => 'all',
            'skill_level_min' => 2.5,
            'skill_level_max' => 4.5,
            'status' => 'in_progress',
            'court_fee' => 0,
            'queue_version' => 5,
            'slug' => 'demo-open-play-friday-dinks',
            'match_format' => 'fair_queue',
            'play_mode' => 'doubles',
            'visibility' => 'public',
            'share_token' => 'demo-op-share-2',
            'published_at' => now()->subDays(5),
            'settings' => $this->json($sessionConfig['settings']),
            'scoring_config' => $this->json($sessionConfig['scoring_config']),
            'queue_config' => $this->json($sessionConfig['queue_config']),
            'progression_config' => $this->json(['qualify_count' => 4, 'playoff_rounds' => 1]),
            'progression_state' => $this->json(['stage' => 'qualifying', 'completed_rounds' => 1]),
            'team_mode' => 'ad_hoc',
            'rounds_planned' => 4,
            'current_round' => 2,
            'require_score_verification' => 0,
            'started_at' => now()->subMinutes(50),
            'automation_mode' => 'semi_auto',
            'competition_stage' => 'qualifying',
            'min_qualifying_games' => 2,
            'max_consecutive_games' => 3,
            'min_rest_minutes' => 5,
            'is_ranked' => 1,
            'version' => 5,
        ]);
        $this->put('open_play_sessions', ['id' => 5003], [
            'tenant_id' => $this->secondTenantId,
            'court_id' => $this->courts['club1'],
            'organizer_type' => 'community',
            'organizer_id' => $this->clubs['venue'],
            'host_id' => $this->users['organizer2'],
            'title' => 'Morning Mixer',
            'description' => 'Community-organized session open for registration with unpaid entries.',
            'starts_at' => now()->addDays(3)->setTime(8, 0),
            'ends_at' => now()->addDays(3)->setTime(11, 0),
            'registration_deadline' => now()->addDays(2),
            'max_participants' => 16,
            'fee' => 200,
            'member_fee' => 160,
            'session_type' => 'open_play',
            'skill_level' => 'all',
            'status' => 'registration_open',
            'court_fee' => 0,
            'queue_version' => 0,
            'slug' => 'demo-open-play-morning-mixer',
            'match_format' => 'random',
            'play_mode' => 'doubles',
            'visibility' => 'public',
            'share_token' => 'demo-op-share-3',
            'published_at' => now()->subDay(),
            'settings' => $this->json($sessionConfig['settings']),
            'scoring_config' => $this->json($sessionConfig['scoring_config']),
            'queue_config' => $this->json($sessionConfig['queue_config']),
            'progression_config' => $this->json(['qualify_count' => 4, 'playoff_rounds' => 1]),
            'team_mode' => 'ad_hoc',
            'automation_mode' => 'manual',
            'competition_stage' => 'qualifying',
            'min_rest_minutes' => 5,
            'is_ranked' => 0,
            'version' => 1,
        ]);
        $this->put('open_play_sessions', ['id' => 5004], [
            'tenant_id' => $this->secondTenantId,
            'court_id' => $this->courts['club2'],
            'organizer_type' => 'venue',
            'organizer_id' => $this->users['owner2'],
            'host_id' => $this->users['owner2'],
            'title' => 'Advanced Ladder Draft',
            'description' => 'Unpublished draft session used to demo the organizer draft flow.',
            'starts_at' => now()->addDays(7)->setTime(18, 0),
            'ends_at' => now()->addDays(7)->setTime(21, 0),
            'max_participants' => 12,
            'fee' => 300,
            'member_fee' => 250,
            'session_type' => 'open_play',
            'skill_level' => 'advanced',
            'skill_level_min' => 3.5,
            'skill_level_max' => 5.0,
            'status' => 'draft',
            'slug' => 'demo-open-play-advanced-ladder',
            'match_format' => 'random',
            'play_mode' => 'doubles',
            'visibility' => 'private',
            'share_token' => 'demo-op-share-4',
            'settings' => $this->json($sessionConfig['settings']),
            'scoring_config' => $this->json($sessionConfig['scoring_config']),
            'team_mode' => 'ad_hoc',
            'automation_mode' => 'manual',
            'competition_stage' => 'qualifying',
            'is_ranked' => 1,
            'version' => 1,
        ]);

        $this->put('open_play_session_courts', ['id' => 5001], [
            'open_play_session_id' => 5001,
            'court_id' => $this->courts['arena1'],
        ]);
        $this->put('open_play_session_courts', ['id' => 5002], [
            'open_play_session_id' => 5002,
            'court_id' => $this->courts['arena2'],
        ]);
        $this->put('open_play_session_courts', ['id' => 5003], [
            'open_play_session_id' => 5003,
            'court_id' => $this->courts['club1'],
        ]);
        $this->put('open_play_session_courts', ['id' => 5004], [
            'open_play_session_id' => 5004,
            'court_id' => $this->courts['club2'],
        ]);

        $participant = function (int $id, int $sessionId, int $userId, string $checkIn, string $state, ?int $queuePosition, int $gamesPlayed, int $feePaid, string $feeStatus, int $isMember, ?string $checkedInAt = null): void {
            $this->put('open_play_participants', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'user_id' => $userId,
                'check_in_status' => $checkIn,
                'status' => $state,
                'participant_state' => $state,
                'queue_position' => $queuePosition,
                'queue_state' => $queuePosition !== null ? 'waiting' : null,
                'fee_due' => 200,
                'fee_paid' => $feePaid,
                'fee_status' => $feeStatus,
                'is_member' => $isMember,
                'games_played' => $gamesPlayed,
                'checked_in_at' => $checkedInAt,
                'fairness_score' => round($gamesPlayed * 10 + $queuePosition, 2),
                'consecutive_games' => min($gamesPlayed, 2),
                'unique_partners_count' => $gamesPlayed,
                'unique_opponents_count' => $gamesPlayed * 2,
                'last_played_at' => $gamesPlayed > 0 ? now()->subMinutes(20 + $id) : null,
                'version' => 1,
            ]);
        };

        $completedStates = 'checked_out';
        $participant(5001, 5001, $this->users['player'], 'checked_in', $completedStates, null, 2, 200, 'paid', 1, now()->subDays(7)->setTime(8, 45)->toDateTimeString());
        $participant(5002, 5001, $this->users['player2'], 'checked_in', $completedStates, null, 2, 200, 'paid', 1, now()->subDays(7)->setTime(8, 47)->toDateTimeString());
        $participant(5003, 5001, $this->users['player3'], 'checked_in', $completedStates, null, 2, 200, 'paid', 0, now()->subDays(7)->setTime(8, 50)->toDateTimeString());
        $participant(5004, 5001, $this->users['player4'], 'checked_in', $completedStates, null, 2, 200, 'paid', 0, now()->subDays(7)->setTime(8, 52)->toDateTimeString());
        $participant(5005, 5001, $this->users['player5'], 'checked_in', $completedStates, null, 2, 200, 'paid', 1, now()->subDays(7)->setTime(8, 55)->toDateTimeString());
        $participant(5006, 5001, $this->users['player6'], 'checked_in', $completedStates, null, 2, 200, 'paid', 0, now()->subDays(7)->setTime(8, 57)->toDateTimeString());
        $participant(5007, 5001, $this->users['player7'], 'checked_in', $completedStates, null, 2, 200, 'paid', 0, now()->subDays(7)->setTime(9, 0)->toDateTimeString());
        $participant(5008, 5001, $this->users['player8'], 'checked_in', $completedStates, null, 2, 200, 'paid', 0, now()->subDays(7)->setTime(9, 2)->toDateTimeString());

        $participant(5009, 5002, $this->users['player'], 'checked_in', 'playing', null, 2, 250, 'paid', 1, now()->subMinutes(55)->toDateTimeString());
        $participant(5010, 5002, $this->users['player2'], 'checked_in', 'resting', null, 1, 250, 'paid', 1, now()->subMinutes(55)->toDateTimeString());
        $participant(5011, 5002, $this->users['player3'], 'checked_in', 'waiting', 1, 1, 250, 'paid', 0, now()->subMinutes(54)->toDateTimeString());
        $participant(5012, 5002, $this->users['player4'], 'checked_in', 'playing', null, 1, 250, 'paid', 0, now()->subMinutes(54)->toDateTimeString());
        $participant(5013, 5002, $this->users['player5'], 'checked_in', 'resting', null, 1, 250, 'paid', 1, now()->subMinutes(53)->toDateTimeString());
        $participant(5014, 5002, $this->users['player6'], 'checked_in', 'waiting', 2, 0, 0, 'unpaid', 0, now()->subMinutes(52)->toDateTimeString());
        $participant(5015, 5002, $this->users['player7'], 'checked_in', 'playing', null, 1, 250, 'paid', 0, now()->subMinutes(51)->toDateTimeString());
        $participant(5016, 5002, $this->users['player8'], 'checked_in', 'waiting', 3, 0, 250, 'paid', 0, now()->subMinutes(50)->toDateTimeString());

        $registrationIndex = 5017;
        foreach ($this->players as $userId) {
            $participant($registrationIndex, 5003, $userId, 'registered', 'registered', null, 0, 0, 'unpaid', 0);
            $registrationIndex++;
        }

        $team = function (int $id, int $sessionId, string $name, int $seed, int $memberA, int $memberB): void {
            $this->put('open_play_teams', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'name' => $name,
                'seed' => $seed,
                'status' => 'active',
                'version' => 1,
            ]);
            $this->put('open_play_team_members', ['id' => ($id - 5001) * 2 + 5001], [
                'open_play_team_id' => $id,
                'open_play_participant_id' => $memberA,
            ]);
            $this->put('open_play_team_members', ['id' => ($id - 5001) * 2 + 5002], [
                'open_play_team_id' => $id,
                'open_play_participant_id' => $memberB,
            ]);
        };
        $team(5001, 5001, 'Team Ace', 1, 5001, 5002);
        $team(5002, 5001, 'Team Smash', 2, 5003, 5004);
        $team(5003, 5001, 'Team Dink', 3, 5005, 5006);
        $team(5004, 5001, 'Team Rally', 4, 5007, 5008);

        $opMatch = function (int $id, int $sessionId, ?int $courtId, int $round, int $matchNumber, array $teamA, array $teamB, ?int $winnerSide, ?string $score, string $status, ?string $startedAt, ?string $endedAt, ?int $gameMatchId = null): void {
            $this->put('open_play_matches', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'court_id' => $courtId,
                'match_id' => $gameMatchId,
                'round_number' => $round,
                'match_number' => $matchNumber,
                'court_tier' => '1',
                'team_a' => $this->json($teamA),
                'team_b' => $this->json($teamB),
                'score' => $score,
                'winner_side' => $winnerSide,
                'status' => $status,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'called_at' => $status === 'scheduled' ? null : now()->subMinutes(60 + $id),
                'confirmed_at' => $status === 'completed' ? $endedAt : null,
                'scoring_mode' => 'live_scorer',
                'scorer_user_id' => $this->users['scorer'],
                'stage' => 'qualifying',
                'round_name' => $round === 2 ? 'Qualifying Round 2' : 'Qualifying Round 1',
                'processed_at' => $status === 'completed' ? $endedAt : null,
                'version' => $status === 'completed' ? 2 : 1,
            ]);
        };

        $opMatch(5001, 5001, $this->courts['arena1'], 1, 1, [5001, 5002], [5003, 5004], 0, '11-7, 11-5', 'completed', now()->subDays(7)->setTime(9, 15)->toDateTimeString(), now()->subDays(7)->setTime(9, 45)->toDateTimeString(), 5001);
        $opMatch(5002, 5001, $this->courts['arena1'], 1, 2, [5005, 5006], [5007, 5008], 1, '11-9, 11-6', 'completed', now()->subDays(7)->setTime(9, 50)->toDateTimeString(), now()->subDays(7)->setTime(10, 20)->toDateTimeString(), 5002);
        $opMatch(5003, 5001, $this->courts['arena1'], 2, 1, [5001, 5002], [5005, 5006], 1, '9-11, 11-8, 11-6', 'completed', now()->subDays(7)->setTime(10, 40)->toDateTimeString(), now()->subDays(7)->setTime(11, 10)->toDateTimeString(), 5003);
        $opMatch(5004, 5001, $this->courts['arena1'], 2, 2, [5003, 5004], [5007, 5008], 0, '11-8, 11-10', 'completed', now()->subDays(7)->setTime(11, 15)->toDateTimeString(), now()->subDays(7)->setTime(11, 45)->toDateTimeString(), 5004);

        $opMatch(5005, 5002, $this->courts['arena2'], 2, 1, [5009, 5012], [5010, 5015], null, null, 'in_progress', now()->subMinutes(15)->toDateTimeString(), null, 5005);
        $opMatch(5006, 5002, $this->courts['arena2'], 1, 2, [5011, 5014], [5013, 5016], 0, '11-9, 11-7', 'awaiting_confirmation', now()->subMinutes(40)->toDateTimeString(), now()->subMinutes(20)->toDateTimeString(), 5006);
        $opMatch(5007, 5002, $this->courts['arena2'], 2, 2, [5009, 5011], [5012, 5013], null, null, 'ready', null, null);

        $queueGame = function (int $id, int $sessionId, int $courtId, array $teamA, array $teamB, ?string $startedAt, ?string $endedAt, ?int $winner): void {
            $this->put('open_play_queue_games', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'court_id' => $courtId,
                'team_a' => $this->json($teamA),
                'team_b' => $this->json($teamB),
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'winner' => $winner,
            ]);
        };
        $queueGame(5001, 5002, $this->courts['arena2'], [5009, 5012], [5010, 5015], now()->subMinutes(15)->toDateTimeString(), null, null);
        $queueGame(5002, 5002, $this->courts['arena2'], [5011, 5014], [5013, 5016], now()->subMinutes(40)->toDateTimeString(), now()->subMinutes(20)->toDateTimeString(), 0);
        $queueGame(5003, 5002, $this->courts['arena2'], [5009, 5011], [5012, 5013], now()->subMinutes(5)->toDateTimeString(), null, null);

        $rotation = function (int $id, int $sessionId, int $participantA, int $participantB, string $relationType, int $timesPlayed): void {
            $this->put('open_play_rotation_history', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'participant_a_id' => min($participantA, $participantB),
                'participant_b_id' => max($participantA, $participantB),
                'relation_type' => $relationType,
                'times_played' => $timesPlayed,
            ]);
        };
        $rotation(5001, 5001, 5001, 5002, 'partner', 2);
        $rotation(5002, 5001, 5003, 5004, 'partner', 2);
        $rotation(5003, 5001, 5005, 5006, 'partner', 2);
        $rotation(5004, 5001, 5007, 5008, 'partner', 2);
        $rotation(5005, 5001, 5001, 5003, 'opponent', 1);
        $rotation(5006, 5001, 5002, 5004, 'opponent', 1);
        $rotation(5007, 5001, 5005, 5007, 'opponent', 1);
        $rotation(5008, 5001, 5006, 5008, 'opponent', 1);

        $allocation = function (int $id, int $sessionId, int $courtId, string $status, ?int $currentMatchId, ?string $reservedAt, ?string $assignedAt, ?string $releasedAt): void {
            $this->put('open_play_court_allocations', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'court_id' => $courtId,
                'status' => $status,
                'current_match_id' => $currentMatchId,
                'reserved_at' => $reservedAt,
                'assigned_at' => $assignedAt,
                'released_at' => $releasedAt,
                'scoring_mode' => 'live_scorer',
                'scorer_user_id' => $this->users['scorer'],
                'version' => 2,
            ]);
        };
        $allocation(5001, 5001, $this->courts['arena1'], 'available', null, null, now()->subDays(7)->setTime(9, 0)->toDateTimeString(), now()->subDays(7)->setTime(11, 50)->toDateTimeString());
        $allocation(5002, 5002, $this->courts['arena2'], 'in_play', 5005, null, now()->subMinutes(50)->toDateTimeString(), null);
        $allocation(5003, 5003, $this->courts['club1'], 'reserved', null, now()->subHours(6)->toDateTimeString(), null, null);
        $allocation(5004, 5004, $this->courts['club2'], 'available', null, null, null, null);

        $feePayment = function (int $id, int $sessionId, ?int $participantId, string $kind, ?int $payerId, float $amount, string $method, int $receivedBy, ?string $receivedAt, ?string $receiptUrl = null): void {
            $this->put('open_play_fee_payments', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'open_play_participant_id' => $participantId,
                'kind' => $kind,
                'payer_id' => $payerId,
                'beneficiary_type' => $kind === 'court_fee' ? 'venue' : 'venue',
                'beneficiary_id' => $sessionId === 5003 || $sessionId === 5004 ? $this->secondTenantId : $this->arenaTenantId,
                'amount' => $amount,
                'currency' => 'PHP',
                'method' => $method,
                'status' => 'confirmed',
                'reference_number' => sprintf('DEMO-OPF-%04d', $id),
                'receipt_url' => $receiptUrl,
                'received_by' => $receivedBy,
                'received_at' => $receivedAt,
                'idempotency_key' => sprintf('demo-opf-%04d', $id),
            ]);
        };

        $feePayment(5001, 5001, 5001, 'session_fee', $this->users['player'], 200, 'gcash', $this->users['owner'], now()->subDays(8)->toDateTimeString());
        $feePayment(5002, 5001, 5002, 'session_fee', $this->users['player2'], 200, 'gcash', $this->users['owner'], now()->subDays(8)->toDateTimeString());
        $feePayment(5003, 5001, 5003, 'session_fee', $this->users['player3'], 200, 'cash', $this->users['owner'], now()->subDays(7)->setTime(8, 50)->toDateTimeString());
        $feePayment(5004, 5001, 5004, 'session_fee', $this->users['player4'], 200, 'cash', $this->users['owner'], now()->subDays(7)->setTime(8, 52)->toDateTimeString());
        $feePayment(5005, 5001, 5005, 'session_fee', $this->users['player5'], 150, 'gcash', $this->users['owner'], now()->subDays(8)->toDateTimeString());
        $feePayment(5006, 5001, 5006, 'session_fee', $this->users['player6'], 200, 'cash', $this->users['owner'], now()->subDays(7)->setTime(8, 57)->toDateTimeString());
        $feePayment(5007, 5001, 5007, 'session_fee', $this->users['player7'], 200, 'gcash', $this->users['owner'], now()->subDays(7)->setTime(9, 0)->toDateTimeString());
        $feePayment(5008, 5001, 5008, 'session_fee', $this->users['player8'], 200, 'gcash', $this->users['owner'], now()->subDays(7)->setTime(9, 2)->toDateTimeString());
        $feePayment(5009, 5002, null, 'court_fee', null, 150, 'internal', $this->users['owner'], now()->subMinutes(50)->toDateTimeString());
        $feePayment(5010, 5003, 5017, 'session_fee', $this->users['player'], 200, 'gcash', $this->users['organizer2'], now()->subHours(20)->toDateTimeString(), '/payments/proof/demo-opf-5010.jpg');

        $this->put('open_play_fee_refunds', ['id' => 5001], [
            'open_play_fee_payment_id' => 5002,
            'amount' => 200,
            'reason' => 'Participant withdrew before round two started.',
            'refunded_by' => $this->users['owner'],
            'idempotency_key' => 'demo-opfr-5001',
        ]);

        $this->put('open_play_qualification_snapshots', ['id' => 5001], [
            'open_play_session_id' => 5001,
            'frozen_by' => $this->users['owner'],
            'tiebreaker_policy' => $this->json([
                'head_to_head' => true,
                'point_differential' => true,
                'games_won' => true,
                'random_draw' => false,
            ]),
            'standings_snapshot' => $this->json([
                ['team_id' => 5001, 'name' => 'Team Ace', 'wins' => 2, 'losses' => 0, 'point_diff' => 9],
                ['team_id' => 5003, 'name' => 'Team Dink', 'wins' => 1, 'losses' => 1, 'point_diff' => 2],
                ['team_id' => 5002, 'name' => 'Team Smash', 'wins' => 1, 'losses' => 1, 'point_diff' => -1],
                ['team_id' => 5004, 'name' => 'Team Rally', 'wins' => 0, 'losses' => 2, 'point_diff' => -10],
            ]),
            'qualified_ids' => $this->json([5001, 5003]),
            'qualify_count' => 2,
            'pairing_strategy' => 'random',
            'frozen_at' => now()->subDays(7)->setTime(11, 45),
        ]);

        $automationLog = function (int $id, int $sessionId, ?int $actorId, string $action, string $stage, array $payload, string $createdAt): void {
            $this->put('open_play_automation_logs', ['id' => $id], [
                'open_play_session_id' => $sessionId,
                'actor_id' => $actorId,
                'action' => $action,
                'stage' => $stage,
                'payload' => $this->json($payload),
                'created_at' => $createdAt,
            ]);
        };
        $automationLog(5001, 5001, null, 'courts_allocated', 'qualifying', ['courts' => [$this->courts['arena1']]], now()->subDays(7)->setTime(9, 0)->toDateTimeString());
        $automationLog(5002, 5001, null, 'matches_generated', 'qualifying', ['round' => 1, 'matches' => 2], now()->subDays(7)->setTime(9, 10)->toDateTimeString());
        $automationLog(5003, 5001, null, 'matches_generated', 'qualifying', ['round' => 2, 'matches' => 2], now()->subDays(7)->setTime(10, 35)->toDateTimeString());
        $automationLog(5004, 5001, null, 'session_completed', 'completed', ['rounds' => 2], now()->subDays(7)->setTime(11, 50)->toDateTimeString());
        $automationLog(5005, 5002, $this->users['owner'], 'queue_rebalanced', 'qualifying', ['reason' => 'fairness_score', 'moved' => 2], now()->subMinutes(30)->toDateTimeString());
        $automationLog(5006, 5002, null, 'match_queued', 'qualifying', ['match_id' => 5007, 'court' => $this->courts['arena2']], now()->subMinutes(10)->toDateTimeString());
    }

    private function seedBookingsAndPayments(): void
    {
        $booking = function (int $id, int $tenantId, int $courtId, ?int $userId, string $reference, string $startsAt, string $endsAt, float $amount, string $status, ?string $notes, ?int $createdBy, string $source, ?string $paymentMethod, ?string $holdExpiresAt, ?string $guestName = null, ?string $guestPhone = null, ?string $guestEmail = null): void {
            $this->put('bookings', ['id' => $id], [
                'tenant_id' => $tenantId,
                'court_id' => $courtId,
                'user_id' => $userId,
                'booking_reference' => $reference,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'total_amount' => $amount,
                'status' => $status,
                'notes' => $notes,
                'created_by' => $createdBy,
                'source' => $source,
                'payment_method' => $paymentMethod,
                'hold_expires_at' => $holdExpiresAt,
                'guest_name' => $guestName,
                'guest_phone' => $guestPhone,
                'guest_email' => $guestEmail,
                'version' => 1,
            ]);
            $this->bookings[(string) $id] = $id;
        };

        $booking(5001, $this->arenaTenantId, $this->courts['arena1'], $this->users['player'], 'CF-DEMO-0001', now()->subDay()->setTime(18, 0)->toDateTimeString(), now()->subDay()->setTime(20, 0)->toDateTimeString(), 1000, 'completed', 'Doubles practice session.', $this->users['player'], 'player_app', 'gcash', null);
        $booking(5002, $this->arenaTenantId, $this->courts['arena2'], $this->users['player2'], 'CF-DEMO-0002', now()->subDay()->setTime(19, 0)->toDateTimeString(), now()->subDay()->setTime(20, 0)->toDateTimeString(), 400, 'completed', null, $this->users['player2'], 'player_app', 'gcash', null);
        $booking(5003, $this->arenaTenantId, $this->courts['arena1'], $this->users['player3'], 'CF-DEMO-0003', now()->addDay()->setTime(18, 0)->toDateTimeString(), now()->addDay()->setTime(19, 0)->toDateTimeString(), 500, 'confirmed', null, $this->users['player3'], 'player_app', 'gcash', null);
        $booking(5004, $this->arenaTenantId, $this->courts['arena2'], $this->users['player4'], 'CF-DEMO-0004', now()->addDay()->setTime(19, 0)->toDateTimeString(), now()->addDay()->setTime(21, 0)->toDateTimeString(), 800, 'confirmed', 'Beginner friendly slot.', $this->users['player4'], 'player_app', 'maya', null);
        $booking(5005, $this->arenaTenantId, $this->courts['arena1'], $this->users['player5'], 'CF-DEMO-0005', now()->addDays(2)->setTime(17, 0)->toDateTimeString(), now()->addDays(2)->setTime(18, 0)->toDateTimeString(), 500, 'pending', 'Awaiting payment confirmation.', $this->users['player5'], 'player_app', 'bank_transfer', now()->addMinutes(10)->toDateTimeString());
        $booking(5006, $this->arenaTenantId, $this->courts['arena1'], $this->users['player6'], 'CF-DEMO-0006', now()->subDays(2)->setTime(16, 0)->toDateTimeString(), now()->subDays(2)->setTime(17, 0)->toDateTimeString(), 500, 'cancelled', 'Cancelled due to rain out.', $this->users['player6'], 'player_app', 'gcash', null);
        $booking(5007, $this->secondTenantId, $this->courts['club1'], $this->users['player7'], 'CF-DEMO-0007', now()->subDays(3)->setTime(15, 0)->toDateTimeString(), now()->subDays(3)->setTime(17, 0)->toDateTimeString(), 700, 'completed', null, $this->users['player7'], 'player_app', 'cash', null);
        $booking(5008, $this->secondTenantId, $this->courts['club1'], null, 'CF-DEMO-0008', now()->subDays(3)->setTime(17, 0)->toDateTimeString(), now()->subDays(3)->setTime(18, 0)->toDateTimeString(), 350, 'completed', 'Walk-in guest paid cash at the desk.', $this->users['frontdesk'], 'walk_in', 'cash', null, 'Juan Dela Cruz', '+63 917 555 0101', 'juan.guest@demo.courtflex.test');
        $booking(5009, $this->secondTenantId, $this->courts['club2'], null, 'CF-DEMO-0009', now()->addDays(1)->setTime(10, 0)->toDateTimeString(), now()->addDays(1)->setTime(11, 0)->toDateTimeString(), 300, 'pending', 'Guest holds a slot pending QR payment.', $this->users['owner2'], 'walk_in', 'qrph', now()->addMinutes(25)->toDateTimeString(), 'Maria Guest', '+63 917 555 0102', 'maria.guest@demo.courtflex.test');
        $booking(5010, $this->arenaTenantId, $this->courts['arena1'], $this->users['player8'], 'CF-DEMO-0010', now()->subDay()->setTime(21, 0)->toDateTimeString(), now()->subDay()->setTime(22, 0)->toDateTimeString(), 500, 'expired', null, $this->users['player8'], 'player_app', null, now()->subDay()->setTime(20, 45)->toDateTimeString());
        $booking(5011, $this->arenaTenantId, $this->courts['arena2'], $this->users['player'], 'CF-DEMO-0011', now()->addDays(2)->setTime(19, 30)->toDateTimeString(), now()->addDays(2)->setTime(21, 0)->toDateTimeString(), 600, 'confirmed', null, $this->users['player'], 'player_app', 'gcash', null);
        $booking(5012, $this->secondTenantId, $this->courts['club1'], $this->users['player2'], 'CF-DEMO-0012', now()->addDays(3)->setTime(8, 0)->toDateTimeString(), now()->addDays(3)->setTime(11, 0)->toDateTimeString(), 200, 'confirmed', 'Morning Mixer reservation.', $this->users['player2'], 'player_app', 'gcash', null);

        $bookingParticipant = function (int $id, int $bookingId, ?int $userId, ?string $guestName, ?string $guestEmail): void {
            $this->put('booking_participants', ['id' => $id], [
                'booking_id' => $bookingId,
                'user_id' => $userId,
                'guest_name' => $guestName,
                'guest_email' => $guestEmail,
                'status' => 'confirmed',
            ]);
        };
        $bookingParticipant(5001, 5001, $this->users['player'], null, null);
        $bookingParticipant(5002, 5001, $this->users['player2'], null, null);
        $bookingParticipant(5003, 5002, $this->users['player2'], null, null);
        $bookingParticipant(5004, 5003, $this->users['player3'], null, null);
        $bookingParticipant(5005, 5004, $this->users['player4'], null, null);
        $bookingParticipant(5006, 5005, $this->users['player5'], null, null);
        $bookingParticipant(5007, 5006, $this->users['player6'], null, null);
        $bookingParticipant(5008, 5007, $this->users['player7'], null, null);
        $bookingParticipant(5009, 5008, null, 'Juan Dela Cruz', 'juan.guest@demo.courtflex.test');
        $bookingParticipant(5010, 5009, null, 'Maria Guest', 'maria.guest@demo.courtflex.test');
        $bookingParticipant(5011, 5011, $this->users['player'], null, null);
        $bookingParticipant(5012, 5012, $this->users['player2'], null, null);

        $statusHistory = function (int $id, int $bookingId, ?int $changedBy, string $from, string $to, ?string $reason): void {
            $this->put('booking_status_histories', ['id' => $id], [
                'booking_id' => $bookingId,
                'changed_by' => $changedBy,
                'from_status' => $from,
                'to_status' => $to,
                'reason' => $reason,
            ]);
        };
        $statusHistory(5001, 5001, $this->users['player'], 'pending', 'confirmed', 'GCash receipt verified.');
        $statusHistory(5002, 5001, $this->users['frontdesk'], 'confirmed', 'completed', 'Session played.');
        $statusHistory(5003, 5002, $this->users['player2'], 'pending', 'confirmed', 'Auto-confirmed after payment.');
        $statusHistory(5004, 5003, $this->users['player3'], 'pending', 'confirmed', 'Payment submitted.');
        $statusHistory(5005, 5005, $this->users['player5'], 'pending', 'pending', 'Payment under review.');
        $statusHistory(5006, 5006, $this->users['player6'], 'confirmed', 'cancelled', 'Rain out.');
        $statusHistory(5007, 5007, $this->users['owner2'], 'pending', 'confirmed', 'Paid cash at the front desk.');
        $statusHistory(5008, 5008, $this->users['frontdesk'], 'pending', 'completed', 'Walk-in completed.');
        $statusHistory(5009, 5009, $this->users['owner2'], 'pending', 'pending', 'Guest QR payment pending.');
        $statusHistory(5010, 5010, null, 'pending', 'expired', 'Payment hold lapsed.');
        $statusHistory(5011, 5011, $this->users['player'], 'pending', 'confirmed', 'Paid via GCash.');
        $statusHistory(5012, 5012, $this->users['player2'], 'pending', 'confirmed', 'Paid via GCash.');

        $receipt = function (int $id, int $bookingId, string $imageUrl, string $reference, string $status, ?string $rejectionReason, ?int $reviewedBy, ?string $reviewedAt, ?string $receiptText, ?array $inspection): void {
            $this->put('booking_receipts', ['id' => $id], [
                'booking_id' => $bookingId,
                'image_url' => $imageUrl,
                'reference_number' => $reference,
                'status' => $status,
                'rejection_reason' => $rejectionReason,
                'reviewed_by' => $reviewedBy,
                'reviewed_at' => $reviewedAt,
                'receipt_text' => $receiptText,
                'inspection' => $inspection !== null ? $this->json($inspection) : null,
            ]);
        };
        $receipt(5001, 5001, '/payments/proof/demo-booking-5001.jpg', 'DEMO-GCASH-5001', 'approved', null, $this->users['frontdesk'], now()->subDay()->setTime(17, 40)->toDateTimeString(), 'GCASH  P1,000.00  CourtFlex Demo Arena', ['amount_detected' => 1000, 'reference_detected' => 'DEMO-GCASH-5001', 'confidence' => 0.97]);
        $receipt(5002, 5002, '/payments/proof/demo-booking-5002.jpg', 'DEMO-GCASH-5002', 'approved', null, $this->users['frontdesk'], now()->subDay()->setTime(18, 20)->toDateTimeString(), 'GCASH  P400.00', null);
        $receipt(5003, 5008, '/payments/proof/demo-booking-5008.jpg', 'DEMO-CASH-5008', 'in_review', null, null, null, null, null);
        $receipt(5004, 5003, '/payments/proof/demo-booking-5003.jpg', 'DEMO-GCASH-5003', 'rejected', 'Receipt amount does not match the booking total.', $this->users['frontdesk'], now()->subHours(4)->toDateTimeString(), 'GCASH  P250.00', ['amount_detected' => 250, 'expected_amount' => 500, 'confidence' => 0.92]);

        $this->put('guest_booking_codes', ['id' => 5001], [
            'email' => 'juan.guest@demo.courtflex.test',
            'name' => 'Juan Dela Cruz',
            'code_hash' => Hash::make('182736'),
            'attempts' => 0,
            'used_at' => now()->subDays(3),
            'expires_at' => now()->addDays(3),
            'last_sent_at' => now()->subDays(3),
        ]);
        $this->put('guest_booking_codes', ['id' => 5002], [
            'email' => 'maria.guest@demo.courtflex.test',
            'name' => 'Maria Guest',
            'code_hash' => Hash::make('554410'),
            'attempts' => 1,
            'used_at' => null,
            'expires_at' => now()->addMinutes(25),
            'last_sent_at' => now()->subMinutes(5),
        ]);

        $eventBooking = function (int $id, string $eventType, int $eventId, int $bookingId, int $courtId, ?string $endedAt): void {
            $this->put('event_court_bookings', ['id' => $id], [
                'event_type' => $eventType,
                'event_id' => $eventId,
                'booking_id' => $bookingId,
                'court_id' => $courtId,
                'ended_at' => $endedAt,
            ]);
        };
        $eventBooking(5001, 'open_play', 5001, 5001, $this->courts['arena1'], now()->subDays(7)->setTime(12, 0)->toDateTimeString());
        $eventBooking(5002, 'open_play', 5002, 5002, $this->courts['arena2'], null);
        $eventBooking(5003, 'tournament', 5002, 5007, $this->courts['club1'], now()->subDays(3)->setTime(17, 0)->toDateTimeString());
        $eventBooking(5004, 'tournament', 5002, 5008, $this->courts['club1'], now()->subDays(3)->setTime(18, 0)->toDateTimeString());
        $eventBooking(5005, 'open_play', 5003, 5012, $this->courts['club1'], null);
        $eventBooking(5006, 'tournament', 5003, 5004, $this->courts['arena2'], null);

        $bookingPayment = function (int $id, int $bookingId, int $tenantId, ?int $userId, ?int $payerId, float $amount, string $method, string $reference, string $status, ?string $proof, int $recordedBy, string $idempotencyKey): void {
            $this->put('payments', ['id' => $id], [
                'tenant_id' => $tenantId,
                'booking_id' => $bookingId,
                'user_id' => $userId,
                'amount' => $amount,
                'currency' => 'PHP',
                'payment_method' => $method,
                'transaction_reference' => $reference,
                'status' => $status,
                'proof_attachment' => $proof,
                'payer_id' => $payerId,
                'recorded_by' => $recordedBy,
                'idempotency_key' => $idempotencyKey,
            ]);
        };
        $bookingPayment(5101, 5001, $this->arenaTenantId, $this->users['player'], $this->users['player'], 1000, 'gcash', 'DEMO-TX-5101', 'verified', '/payments/proof/demo-booking-5001.jpg', $this->users['frontdesk'], 'demo-pay-5101');
        $bookingPayment(5102, 5002, $this->arenaTenantId, $this->users['player2'], $this->users['player2'], 400, 'gcash', 'DEMO-TX-5102', 'verified', '/payments/proof/demo-booking-5002.jpg', $this->users['frontdesk'], 'demo-pay-5102');
        $bookingPayment(5103, 5003, $this->arenaTenantId, $this->users['player3'], $this->users['player3'], 500, 'gcash', 'DEMO-TX-5103', 'pending', '/payments/proof/demo-booking-5003.jpg', $this->users['player3'], 'demo-pay-5103');
        $bookingPayment(5104, 5007, $this->secondTenantId, $this->users['player7'], $this->users['player7'], 700, 'cash', 'DEMO-TX-5104', 'verified', null, $this->users['owner2'], 'demo-pay-5104');
        // Guest bookings have no user account: user_id is the recorder,
        // payer_id stays null (see Compat\BookingController).
        $bookingPayment(5105, 5008, $this->secondTenantId, $this->users['frontdesk'], null, 350, 'cash', 'DEMO-TX-5105', 'verified', null, $this->users['frontdesk'], 'demo-pay-5105');
        $bookingPayment(5106, 5009, $this->secondTenantId, $this->users['owner2'], null, 300, 'qrph', 'DEMO-TX-5106', 'pending', '/payments/proof/demo-booking-5009.jpg', $this->users['owner2'], 'demo-pay-5106');
        $bookingPayment(5107, 5006, $this->arenaTenantId, $this->users['player6'], $this->users['player6'], 500, 'gcash', 'DEMO-TX-5107', 'rejected', null, $this->users['frontdesk'], 'demo-pay-5107');

        $bookingVerification = function (int $id, int $paymentId, int $verifiedBy, string $status, string $notes, string $verifiedAt): void {
            $this->put('payment_verifications', ['id' => $id], [
                'payment_id' => $paymentId,
                'verified_by' => $verifiedBy,
                'status' => $status,
                'notes' => $notes,
                'verified_at' => $verifiedAt,
            ]);
        };
        $bookingVerification(5101, 5101, $this->users['frontdesk'], 'approved', 'Amount matches GCash confirmation SMS.', now()->subDay()->setTime(17, 42)->toDateTimeString());
        $bookingVerification(5102, 5102, $this->users['frontdesk'], 'approved', 'Verified.', now()->subDay()->setTime(18, 25)->toDateTimeString());
        $bookingVerification(5103, 5104, $this->users['owner2'], 'approved', 'Cash recorded against the daily log.', now()->subDays(3)->setTime(15, 5)->toDateTimeString());
        $bookingVerification(5104, 5107, $this->users['frontdesk'], 'rejected', 'No payment received before the booking was cancelled.', now()->subDays(2)->setTime(16, 30)->toDateTimeString());

        $this->put('refunds', ['id' => 5101], [
            'payment_id' => 5101,
            'processed_by' => $this->users['owner'],
            'amount' => 200,
            'reason' => 'Booking shortened by 30 minutes at the venue.',
            'status' => 'completed',
            'adjustment_type' => 'refund',
            'idempotency_key' => 'demo-refund-5101',
        ]);
    }

    private function seedMatchesAndRatings(): void
    {
        $format = $this->json(['target' => 11, 'win_by' => 2, 'best_of' => 3, 'scoring' => 'side_out']);
        $ratingOf = static function (int $userId): int {
            return (int) (DB::table('player_statistics')->where('user_id', $userId)->value('current_rating') ?? 1200);
        };

        $gameMatch = function (int $id, string $matchType, string $category, ?int $courtId, ?int $sessionId, string $status, ?string $score, ?int $winnerSide, ?string $startedAt, ?string $endedAt, array $extra = []) use ($format): void {
            $this->put('matches', ['id' => $id], array_merge([
                'match_type' => $matchType,
                'category' => $category,
                'format' => $format,
                'status' => $status,
                'venue_id' => $this->arenaTenantId,
                'court_id' => $courtId,
                'session_id' => $sessionId,
                'first_serving' => 0,
                'scorer_id' => $this->users['scorer'],
                'created_by' => $this->users['owner'],
                'score' => $score,
                'winner_side' => $winnerSide,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'version' => 1,
            ], $extra));
            $this->matches[(string) $id] = $id;
        };

        $gameMatch(5001, 'doubles', 'casual', $this->courts['arena1'], 5001, 'completed', '11-7, 11-5', 0, now()->subDays(7)->setTime(9, 15)->toDateTimeString(), now()->subDays(7)->setTime(9, 45)->toDateTimeString(), [
            'submitted_by' => $this->users['scorer'],
            'submitted_at' => now()->subDays(7)->setTime(9, 46)->toDateTimeString(),
            'verified_by' => $this->users['owner'],
            'verified_at' => now()->subDays(7)->setTime(9, 50)->toDateTimeString(),
        ]);
        $gameMatch(5002, 'doubles', 'casual', $this->courts['arena1'], 5001, 'completed', '11-9, 11-6', 1, now()->subDays(7)->setTime(9, 50)->toDateTimeString(), now()->subDays(7)->setTime(10, 20)->toDateTimeString(), [
            'submitted_by' => $this->users['scorer'],
            'submitted_at' => now()->subDays(7)->setTime(10, 21)->toDateTimeString(),
            'verified_by' => $this->users['owner'],
            'verified_at' => now()->subDays(7)->setTime(10, 25)->toDateTimeString(),
        ]);
        $gameMatch(5003, 'doubles', 'casual', $this->courts['arena1'], 5001, 'completed', '9-11, 11-8, 11-6', 1, now()->subDays(7)->setTime(10, 40)->toDateTimeString(), now()->subDays(7)->setTime(11, 10)->toDateTimeString(), [
            'submitted_by' => $this->users['scorer'],
            'submitted_at' => now()->subDays(7)->setTime(11, 11)->toDateTimeString(),
            'verified_by' => $this->users['owner'],
            'verified_at' => now()->subDays(7)->setTime(11, 15)->toDateTimeString(),
        ]);
        $gameMatch(5004, 'doubles', 'casual', $this->courts['arena1'], 5001, 'completed', '11-8, 11-10', 0, now()->subDays(7)->setTime(11, 15)->toDateTimeString(), now()->subDays(7)->setTime(11, 45)->toDateTimeString(), [
            'submitted_by' => $this->users['scorer'],
            'submitted_at' => now()->subDays(7)->setTime(11, 46)->toDateTimeString(),
            'verified_by' => $this->users['owner'],
            'verified_at' => now()->subDays(7)->setTime(11, 48)->toDateTimeString(),
        ]);
        $gameMatch(5005, 'doubles', 'casual', $this->courts['arena2'], 5002, 'in_progress', null, null, now()->subMinutes(15)->toDateTimeString(), null);
        $gameMatch(5006, 'doubles', 'casual', $this->courts['arena2'], 5002, 'awaiting_confirmation', '11-9, 11-7', 0, now()->subMinutes(40)->toDateTimeString(), now()->subMinutes(20)->toDateTimeString());
        $gameMatch(5007, 'doubles', 'casual', $this->courts['arena2'], 5002, 'ready', null, null, null, null);
        $gameMatch(5008, 'singles', 'casual', $this->courts['arena1'], null, 'voided', '11-9', 1, now()->subDays(5)->setTime(14, 0)->toDateTimeString(), now()->subDays(5)->setTime(14, 25)->toDateTimeString(), [
            'void_reason' => 'Recorded on the wrong court; score withdrawn.',
            'dispute_by' => $this->users['player2'],
            'dispute_reason' => 'The match was played on Court 2, not Court 1.',
            'dispute_at' => now()->subDays(5)->setTime(15, 0)->toDateTimeString(),
            'resolution_decision' => 'void',
            'resolution_note' => 'Court assignment mismatch confirmed from CCTV logs.',
            'resolution_by' => $this->adminId,
            'resolution_at' => now()->subDays(4)->setTime(9, 0)->toDateTimeString(),
        ]);

        $matchPlayer = function (int $id, int $matchId, int $userId, int $side, int $position): void {
            $this->put('match_players', ['id' => $id], [
                'match_id' => $matchId,
                'user_id' => $userId,
                'side' => $side,
                'position' => $position,
            ]);
        };
        $matchPlayer(5001, 5001, $this->users['player'], 0, 0);
        $matchPlayer(5002, 5001, $this->users['player2'], 0, 1);
        $matchPlayer(5003, 5001, $this->users['player3'], 1, 0);
        $matchPlayer(5004, 5001, $this->users['player4'], 1, 1);
        $matchPlayer(5005, 5002, $this->users['player5'], 0, 0);
        $matchPlayer(5006, 5002, $this->users['player6'], 0, 1);
        $matchPlayer(5007, 5002, $this->users['player7'], 1, 0);
        $matchPlayer(5008, 5002, $this->users['player8'], 1, 1);
        $matchPlayer(5009, 5005, $this->users['player'], 0, 0);
        $matchPlayer(5010, 5005, $this->users['player4'], 0, 1);
        $matchPlayer(5011, 5005, $this->users['player2'], 1, 0);
        $matchPlayer(5012, 5005, $this->users['player7'], 1, 1);
        $matchPlayer(5013, 5006, $this->users['player3'], 0, 0);
        $matchPlayer(5014, 5006, $this->users['player6'], 0, 1);
        $matchPlayer(5015, 5006, $this->users['player5'], 1, 0);
        $matchPlayer(5016, 5006, $this->users['player8'], 1, 1);

        $this->put('match_events', ['id' => 5001], [
            'match_id' => 5001,
            'seq' => 1,
            'event_uuid' => 'demo-me-5001',
            'type' => 'match_started',
            'winner' => null,
            'scorer_id' => $this->users['scorer'],
        ]);
        $this->put('match_events', ['id' => 5002], [
            'match_id' => 5001,
            'seq' => 2,
            'event_uuid' => 'demo-me-5002',
            'type' => 'match_completed',
            'winner' => 0,
            'scorer_id' => $this->users['scorer'],
        ]);
        $this->put('match_events', ['id' => 5003], [
            'match_id' => 5002,
            'seq' => 1,
            'event_uuid' => 'demo-me-5003',
            'type' => 'match_started',
            'winner' => null,
            'scorer_id' => $this->users['scorer'],
        ]);
        $this->put('match_events', ['id' => 5004], [
            'match_id' => 5002,
            'seq' => 2,
            'event_uuid' => 'demo-me-5004',
            'type' => 'match_completed',
            'winner' => 1,
            'scorer_id' => $this->users['scorer'],
        ]);
        $this->put('match_events', ['id' => 5005], [
            'match_id' => 5005,
            'seq' => 1,
            'event_uuid' => 'demo-me-5005',
            'type' => 'match_started',
            'winner' => null,
            'scorer_id' => $this->users['scorer'],
        ]);
        $this->put('match_events', ['id' => 5006], [
            'match_id' => 5005,
            'seq' => 2,
            'event_uuid' => 'demo-me-5006',
            'type' => 'side_change',
            'winner' => null,
            'scorer_id' => $this->users['scorer'],
        ]);
        $this->put('match_events', ['id' => 5007], [
            'match_id' => 5006,
            'seq' => 1,
            'event_uuid' => 'demo-me-5007',
            'type' => 'match_started',
            'winner' => null,
            'scorer_id' => $this->users['scorer'],
        ]);
        $this->put('match_events', ['id' => 5008], [
            'match_id' => 5006,
            'seq' => 2,
            'event_uuid' => 'demo-me-5008',
            'type' => 'match_completed',
            'winner' => 0,
            'scorer_id' => $this->users['scorer'],
        ]);

        $confirmation = function (int $id, int $matchId, int $playerId, string $confirmedAt): void {
            $this->put('match_confirmations', ['id' => $id], [
                'match_id' => $matchId,
                'player_id' => $playerId,
                'confirmed_at' => $confirmedAt,
            ]);
        };
        $confirmation(5001, 5001, $this->users['player'], now()->subDays(7)->setTime(9, 50)->toDateTimeString());
        $confirmation(5002, 5001, $this->users['player3'], now()->subDays(7)->setTime(9, 52)->toDateTimeString());
        $confirmation(5003, 5002, $this->users['player5'], now()->subDays(7)->setTime(10, 26)->toDateTimeString());
        $confirmation(5004, 5002, $this->users['player7'], now()->subDays(7)->setTime(10, 28)->toDateTimeString());
        $confirmation(5005, 5003, $this->users['player'], now()->subDays(7)->setTime(11, 16)->toDateTimeString());
        $confirmation(5006, 5003, $this->users['player5'], now()->subDays(7)->setTime(11, 18)->toDateTimeString());
        $confirmation(5007, 5004, $this->users['player3'], now()->subDays(7)->setTime(11, 49)->toDateTimeString());
        $confirmation(5008, 5004, $this->users['player7'], now()->subDays(7)->setTime(11, 51)->toDateTimeString());

        $ratingChangeId = 5001;
        foreach ([5001, 5002, 5003, 5004] as $matchId) {
            $players = DB::table('match_players')->where('match_id', $matchId)->orderBy('id')->get();
            foreach ($players as $player) {
                $oldRating = $ratingOf((int) $player->user_id);
                $won = ((int) $player->side) === (int) (DB::table('matches')->where('id', $matchId)->value('winner_side'));
                $change = $won ? 12 : -10;
                $this->put('match_rating_changes', ['id' => $ratingChangeId++], [
                    'match_id' => $matchId,
                    'player_id' => (int) $player->user_id,
                    'type' => 'match_result',
                    'kind' => 'match',
                    'old_rating' => $oldRating,
                    'change' => $change,
                    'new_rating' => $oldRating + $change,
                    'version' => 'elo-v1',
                    'revision' => 0,
                    'result' => $won ? 'win' : 'loss',
                    'eligible' => 1,
                    'reason' => null,
                ]);
            }
        }

        $this->put('match_result_submissions', ['id' => 5001], [
            'open_play_match_id' => 5006,
            'match_id' => 5006,
            'submitted_by' => $this->users['player8'],
            'score' => '11-9, 11-7',
            'winner_side' => 1,
            'recorded_score' => '11-9, 11-7',
            'recorded_winner_side' => 0,
            'status' => 'pending',
        ]);
        $this->put('match_result_submissions', ['id' => 5002], [
            'open_play_match_id' => 5003,
            'match_id' => 5003,
            'submitted_by' => $this->users['player'],
            'score' => '11-9, 11-8, 11-6',
            'winner_side' => 0,
            'recorded_score' => '9-11, 11-8, 11-6',
            'recorded_winner_side' => 1,
            'status' => 'overridden',
            'reviewed_by' => $this->users['owner'],
            'reviewed_at' => now()->subDays(7)->setTime(12, 0)->toDateTimeString(),
        ]);

        $this->put('match_results', ['id' => 5001], [
            'matchable_type' => 'open_play_match',
            'matchable_id' => 5001,
            'participant1_id' => $this->users['player'],
            'participant2_id' => $this->users['player3'],
            'winner_id' => $this->users['player'],
            'scores' => $this->json([[11, 7], [11, 5]]),
            'verified_by' => $this->users['owner'],
            'verified_at' => now()->subDays(7)->setTime(9, 50)->toDateTimeString(),
        ]);
        $this->put('match_results', ['id' => 5002], [
            'matchable_type' => 'open_play_match',
            'matchable_id' => 5003,
            'participant1_id' => $this->users['player'],
            'participant2_id' => $this->users['player5'],
            'winner_id' => $this->users['player5'],
            'scores' => $this->json([[9, 11], [11, 8], [11, 6]]),
            'verified_by' => $this->users['owner'],
            'verified_at' => now()->subDays(7)->setTime(11, 15)->toDateTimeString(),
        ]);
        $this->put('match_results', ['id' => 5003], [
            'matchable_type' => 'open_play_match',
            'matchable_id' => 5004,
            'participant1_id' => $this->users['player3'],
            'participant2_id' => $this->users['player7'],
            'winner_id' => $this->users['player3'],
            'scores' => $this->json([[11, 8], [11, 10]]),
            'verified_by' => $this->users['owner'],
            'verified_at' => now()->subDays(7)->setTime(11, 48)->toDateTimeString(),
        ]);

        $audit = function (int $id, string $entityType, int $entityId, int $actorId, string $action, ?array $previousState, ?array $newState, string $notes): void {
            $this->put('match_result_audits', ['id' => $id], [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'actor_id' => $actorId,
                'action' => $action,
                'previous_state' => $previousState !== null ? $this->json($previousState) : null,
                'new_state' => $newState !== null ? $this->json($newState) : null,
                'notes' => $notes,
            ]);
        };
        $audit(5001, 'match_result', 5001, $this->users['owner'], 'result_recorded', null, ['score' => '11-7, 11-5', 'winner_side' => 0], 'Verified against live scorer log.');
        $audit(5002, 'match_result', 5003, $this->users['owner'], 'result_overridden', ['score' => '9-11, 11-8, 11-6', 'winner_side' => 1], ['score' => '11-9, 11-8, 11-6', 'winner_side' => 0], 'Player submission accepted after review.');

        $umpire = function (int $id, string $eventType, int $eventId, int $courtId, int $userId, int $assignedBy, string $status, ?string $endReason, ?int $endedBy, ?string $startedAt, ?string $endedAt, string $activeKey): void {
            $this->put('umpire_assignments', ['id' => $id], [
                'event_type' => $eventType,
                'event_id' => $eventId,
                'court_id' => $courtId,
                'user_id' => $userId,
                'assigned_by' => $assignedBy,
                'ended_by' => $endedBy,
                'status' => $status,
                'end_reason' => $endReason,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'active_key' => $activeKey,
            ]);
        };
        $umpire(5001, 'open_play', 5002, $this->courts['arena2'], $this->users['scorer'], $this->users['owner'], 'active', null, null, now()->subMinutes(50)->toDateTimeString(), null, 'demo-umpire-5001');
        $umpire(5002, 'tournament', 5003, $this->courts['arena1'], $this->users['frontdesk'], $this->users['owner'], 'active', null, null, now()->addDays(14)->setTime(9, 0)->toDateTimeString(), null, 'demo-umpire-5002');
        $umpire(5003, 'open_play', 5001, $this->courts['arena1'], $this->users['scorer'], $this->users['owner'], 'ended', 'Session completed.', $this->users['owner'], now()->subDays(7)->setTime(9, 0)->toDateTimeString(), now()->subDays(7)->setTime(11, 50)->toDateTimeString(), 'demo-umpire-5003');

        // Assign the account owner's real login as umpire for the demo
        // players' events. Skipped silently when the account is absent
        // (e.g. a freshly migrated database without this user).
        $edmarId = $this->userId('edmarcrescencio856@gmail.com');
        if ($edmarId > 0) {
            $umpire(5004, 'open_play', 5003, $this->courts['club1'], $edmarId, $this->users['owner2'], 'active', null, null, now()->addDays(3)->setTime(8, 0)->toDateTimeString(), null, 'demo-umpire-5004');
            $umpire(5005, 'tournament', 5003, $this->courts['arena2'], $edmarId, $this->users['owner'], 'active', null, null, now()->addDays(14)->setTime(9, 0)->toDateTimeString(), null, 'demo-umpire-5005');

            // Keep the scoring handoff consistent: Edmar runs the scorer
            // desk for the Morning Mixer court he umpires.
            $this->put('open_play_court_allocations', ['id' => 5003], [
                'scorer_user_id' => $edmarId,
            ]);
        }

        $this->put('open_play_dupr_submissions', ['id' => 5001], [
            'open_play_match_id' => 5001,
            'game_match_id' => 5001,
            'dupr_match_id' => 'DEMO-DUPR-M1',
            'status' => 'submitted',
            'payload' => $this->json([
                'match_id' => 5001,
                'scores' => [[11, 7], [11, 5]],
                'winner_side' => 0,
                'players' => [5001, 5002, 5003, 5004],
            ]),
            'response' => $this->json(['accepted' => true, 'dupr_match_id' => 'DEMO-DUPR-M1']),
            'submitted_at' => now()->subDays(7)->setTime(10, 0),
            'attempts' => 1,
        ]);
    }

    private function seedFeedAndFeedback(): void
    {
        $post = function (int $id, int $userId, string $authorType, ?int $authorId, string $category, string $body, string $visibility, string $status, ?int $venueId, ?int $courtId, ?string $eventType, ?int $eventId, int $reactions, int $comments, int $shares, array $extra = []): void {
            $this->put('feed_posts', ['id' => $id], array_merge([
                'user_id' => $userId,
                'author_type' => $authorType,
                'author_id' => $authorId,
                'category' => $category,
                'body' => $body,
                'visibility' => $visibility,
                'status' => $status,
                'venue_id' => $venueId,
                'court_id' => $courtId,
                'event_type' => $eventType,
                'event_id' => $eventId,
                'reactions_count' => $reactions,
                'comments_count' => $comments,
                'shares_count' => $shares,
                'published_at' => $status === 'draft' ? null : now()->subHours(72)->addHours(($id - 5001) * 8),
            ], $extra));
        };

        $post(5001, $this->users['player'], 'user', $this->users['player'], 'community', 'Great games at the Weekend Open Play — thanks to everyone who came out!', 'public', 'published', null, null, null, null, 4, 2, 1, ['title' => null]);
        $post(5002, $this->users['owner'], 'venue', $this->arenaTenantId, 'open_play', 'Friday Night Dinks is live on Court 2. Walk-ins welcome until 9 PM.', 'public', 'published', $this->arenaTenantId, null, 'open_play', 5002, 2, 1, 0);
        $post(5003, $this->users['organizer'], 'user', $this->users['organizer'], 'tournament', 'Demo Summer Open is a wrap — congratulations to the Demo Aces!', 'public', 'published', null, null, 'tournament', 5001, 3, 0, 2, ['cta_label' => 'View results', 'cta_url' => '/tournaments/demo-summer-open']);
        $post(5004, $this->users['organizer'], 'club', $this->clubs['community'], 'club_update', 'Reminder: monthly dues are due on the 1st. GCash and cash are accepted at mixers.', 'members', 'published', null, null, null, null, 1, 1, 0);
        $post(5005, $this->users['player2'], 'user', $this->users['player2'], 'promo', 'Selling a gently used intermediate paddle, 40% off retail.', 'public', 'published', null, null, null, null, 2, 0, 0, ['cta_label' => 'Message me', 'cta_url' => '/players/'.$this->users['player2']]);
        $post(5006, $this->adminId, 'user', $this->adminId, 'announcement', 'Scheduled maintenance: CourtFlex will be briefly unavailable this Sunday 2-3 AM.', 'public', 'published', null, null, null, null, 0, 0, 0, ['is_pinned' => 1, 'priority' => 10]);
        $post(5007, $this->users['owner'], 'venue', $this->arenaTenantId, 'court_ad', 'Weekday morning rates: Demo Court 1 is 20% off before noon.', 'public', 'published', $this->arenaTenantId, $this->courts['arena1'], null, null, 1, 0, 1, ['is_sponsored' => 1, 'expires_at' => now()->addDays(14)]);
        $post(5008, $this->users['player2'], 'user', $this->users['player2'], 'event', 'Drafting a Cebu road trip for the Community Cup — comment if you want a seat.', 'members', 'draft', null, null, 'tournament', 5002, 0, 0, 0);

        $image = function (int $id, int $postId, string $path, int $width, int $height, int $position): void {
            $this->put('feed_post_images', ['id' => $id], [
                'feed_post_id' => $postId,
                'path' => $path,
                'width' => $width,
                'height' => $height,
                'position' => $position,
            ]);
        };
        $image(5001, 5001, '/images/demo/feed-open-play-1.jpg', 1200, 800, 0);
        $image(5002, 5001, '/images/demo/feed-open-play-2.jpg', 1200, 800, 1);
        $image(5003, 5002, '/images/demo/feed-friday-dinks.jpg', 1080, 1080, 0);
        $image(5004, 5003, '/images/demo/feed-summer-open-podium.jpg', 1200, 900, 0);

        $tag = function (int $id, int $postId, int $userId, ?string $notifiedAt): void {
            $this->put('feed_post_tags', ['id' => $id], [
                'feed_post_id' => $postId,
                'user_id' => $userId,
                'notified_at' => $notifiedAt,
            ]);
        };
        $tag(5001, 5001, $this->users['player2'], now()->subHours(28)->toDateTimeString());
        $tag(5002, 5001, $this->users['player3'], now()->subHours(28)->toDateTimeString());
        $tag(5003, 5003, $this->users['player2'], now()->subHours(20)->toDateTimeString());
        $tag(5004, 5002, $this->users['player5'], now()->subHours(6)->toDateTimeString());

        $comment = function (int $id, int $postId, int $userId, ?int $parentId, string $body, ?string $editedAt = null): void {
            $this->put('feed_comments', ['id' => $id], [
                'feed_post_id' => $postId,
                'user_id' => $userId,
                'parent_id' => $parentId,
                'body' => $body,
                'status' => 'visible',
                'edited_at' => $editedAt,
            ]);
        };
        $comment(5001, 5001, $this->users['player2'], null, 'Same time next weekend?');
        $comment(5002, 5001, $this->users['player3'], 5001, 'Count me in — I will bring balls.');
        $comment(5003, 5002, $this->users['player6'], null, 'Is the session beginner friendly?');
        $comment(5004, 5004, $this->users['player5'], null, 'Can I pay via QRPh next week?');
        $comment(5005, 5003, $this->users['player4'], null, 'Well played everyone!');
        $comment(5006, 5005, $this->users['player7'], null, 'Is the paddle still available?', now()->subHours(2)->toDateTimeString());

        $reaction = function (int $id, int $postId, int $userId, string $type): void {
            $this->put('feed_reactions', ['id' => $id], [
                'feed_post_id' => $postId,
                'user_id' => $userId,
                'type' => $type,
            ]);
        };
        $reaction(5001, 5001, $this->users['player2'], 'like');
        $reaction(5002, 5001, $this->users['player3'], 'love');
        $reaction(5003, 5001, $this->users['player4'], 'celebrate');
        $reaction(5004, 5001, $this->users['player5'], 'like');
        $reaction(5005, 5002, $this->users['player6'], 'support');
        $reaction(5006, 5002, $this->users['player7'], 'like');
        $reaction(5007, 5003, $this->users['player2'], 'celebrate');
        $reaction(5008, 5003, $this->users['player5'], 'celebrate');
        $reaction(5009, 5003, $this->users['player8'], 'like');
        $reaction(5010, 5004, $this->users['player6'], 'like');
        $reaction(5011, 5005, $this->users['player7'], 'like');
        $reaction(5012, 5005, $this->users['player8'], 'love');
        $reaction(5013, 5007, $this->users['player3'], 'like');
        $reaction(5014, 5006, $this->users['player'], 'support');
        $reaction(5015, 5004, $this->users['player4'], 'support');
        $reaction(5016, 5007, $this->users['player6'], 'like');

        $share = function (int $id, int $postId, int $userId, string $channel): void {
            $this->put('feed_shares', ['id' => $id], [
                'feed_post_id' => $postId,
                'user_id' => $userId,
                'channel' => $channel,
            ]);
        };
        $share(5001, 5001, $this->users['player4'], 'copy_link');
        $share(5002, 5003, $this->users['player8'], 'facebook');
        $share(5003, 5003, $this->users['player2'], 'message');
        $share(5004, 5007, $this->users['player3'], 'copy_link');

        $report = function (int $id, int $userId, string $subjectType, int $subjectId, string $reason, ?string $details, string $status, ?int $resolvedBy, ?string $resolvedAt): void {
            $this->put('feed_reports', ['id' => $id], [
                'user_id' => $userId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'reason' => $reason,
                'details' => $details,
                'status' => $status,
                'resolved_by' => $resolvedBy,
                'resolved_at' => $resolvedAt,
            ]);
        };
        $report(5001, $this->users['player3'], 'feed_post', 5005, 'spam', 'The paddle listing looks like a reseller post.', 'resolved', $this->adminId, now()->subDay()->toDateTimeString());
        $report(5002, $this->users['player6'], 'feed_comment', 5003, 'harassment', 'Comment used offensive language.', 'open', null, null);

        $this->put('feed_restrictions', ['id' => 5001], [
            'user_id' => $this->users['player7'],
            'reason' => 'Temporary posting cooldown after repeated off-topic replies (demo).',
            'ends_at' => now()->addDays(7),
            'created_by' => $this->adminId,
            'lifted_at' => null,
            'lifted_by' => null,
        ]);

        $feedback = function (int $id, int $userId, string $submitterRole, string $category, string $subject, string $message, ?int $rating, string $status, string $priority, ?string $appVersion, ?string $platform, ?string $moduleReference, ?int $assignedTo, ?int $resolvedBy, ?string $resolvedAt, ?string $archivedAt = null): void {
            $this->put('feedback', ['id' => $id], [
                'user_id' => $userId,
                'submitter_role' => $submitterRole,
                'category' => $category,
                'subject' => $subject,
                'message' => $message,
                'rating' => $rating,
                'status' => $status,
                'priority' => $priority,
                'app_version' => $appVersion,
                'platform' => $platform,
                'module_reference' => $moduleReference,
                'assigned_to' => $assignedTo,
                'resolved_by' => $resolvedBy,
                'resolved_at' => $resolvedAt,
                'archived_at' => $archivedAt,
            ]);
        };
        $feedback(5001, $this->users['player'], 'player', 'booking', 'Booking calendar shows past slots', 'Yesterday 6 PM still appeared selectable, and the booking failed at checkout.', null, 'under_review', 'high', '1.4.0', 'pwa', 'bookings', $this->adminId, null, null);
        $feedback(5002, $this->users['player2'], 'player', 'feature', 'Add DUPR sync toggle per session', 'It would help to opt out of DUPR submissions for casual sessions.', 5, 'in_progress', 'normal', '1.4.0', 'android', 'open_play', $this->adminId, null, null);
        $feedback(5003, $this->users['owner'], 'owner', 'payment', 'Payout report grouping', 'Weekly payout CSV would save me a lot of manual tallying.', 4, 'resolved', 'normal', '1.4.0', 'web', 'payments', $this->adminId, $this->adminId, now()->subDays(5)->toDateTimeString());
        $feedback(5004, $this->users['frontdesk'], 'staff', 'bug', 'Receipt OCR misses QRPh references', 'Scan sometimes drops the last two characters of QRPh references.', null, 'new', 'high', '1.4.0', 'web', 'payment_verification', null, null, null);
        $feedback(5005, $this->users['organizer'], 'organizer', 'tournament', 'Bracket print layout', 'The printable bracket cuts off the third-place match.', 3, 'resolved', 'low', '1.4.0', 'web', 'tournaments', $this->adminId, $this->adminId, now()->subDays(2)->toDateTimeString(), now()->subDay()->toDateTimeString());
        $feedback(5006, $this->users['player5'], 'player', 'ui_ux', 'Dark mode on waitlist badge', 'The waitlist badge is hard to read in dark mode.', null, 'closed', 'low', '1.3.9', 'ios', 'open_play', $this->adminId, $this->adminId, now()->subDays(8)->toDateTimeString(), now()->subDays(7)->toDateTimeString());

        $attachment = function (int $id, int $feedbackId, string $path, string $mime, int $size, ?int $width, ?int $height): void {
            $this->put('feedback_attachments', ['id' => $id], [
                'feedback_id' => $feedbackId,
                'path' => $path,
                'mime' => $mime,
                'size' => $size,
                'width' => $width,
                'height' => $height,
            ]);
        };
        $attachment(5001, 5001, '/images/demo/feedback-booking-error.png', 'image/png', 184320, 1080, 2340);
        $attachment(5002, 5004, '/images/demo/feedback-receipt-scan.jpg', 'image/jpeg', 245760, 1200, 1600);

        $note = function (int $id, int $feedbackId, int $userId, string $body): void {
            $this->put('feedback_notes', ['id' => $id], [
                'feedback_id' => $feedbackId,
                'user_id' => $userId,
                'body' => $body,
            ]);
        };
        $note(5001, 5001, $this->adminId, 'Reproduced on staging; the slot picker ignores the venue timezone.');
        $note(5002, 5001, $this->users['player'], 'It happened again this morning for the 7 AM slot.');
        $note(5003, 5003, $this->adminId, 'Payout CSV export shipped in v1.4.1.');
        $note(5004, 5005, $this->adminId, 'Print CSS fixed; third-place match now renders on page one.');

        $statusChange = function (int $id, int $feedbackId, int $userId, string $from, string $to): void {
            $this->put('feedback_status_changes', ['id' => $id], [
                'feedback_id' => $feedbackId,
                'user_id' => $userId,
                'from_status' => $from,
                'to_status' => $to,
            ]);
        };
        $statusChange(5001, 5001, $this->adminId, 'new', 'under_review');
        $statusChange(5002, 5002, $this->adminId, 'new', 'in_progress');
        $statusChange(5003, 5003, $this->adminId, 'new', 'resolved');
        $statusChange(5004, 5004, $this->adminId, 'new', 'under_review');
        $statusChange(5005, 5005, $this->adminId, 'in_progress', 'resolved');
        $statusChange(5006, 5006, $this->adminId, 'resolved', 'closed');
    }

    private function seedPlatformOperations(): void
    {
        $this->put('organizer_applications', ['id' => 5001], [
            'user_id' => $this->users['applicant'],
            'community_name' => 'Baguio Pickleball Starters',
            'community_type' => 'club',
            'city' => 'Baguio',
            'province' => 'Benguet',
            'about' => 'A growing beginner community looking to run weekly mixers and rookie ladders.',
            'experience' => 'Ran two 16-player round robins at a local gym since March.',
            'social_link' => 'https://facebook.com/baguio-pb-starters',
            'status' => 'pending',
        ]);
        $this->put('organizer_applications', ['id' => 5002], [
            'user_id' => $this->users['organizer2'],
            'community_name' => 'Cebu Community Cup Organizers',
            'community_type' => 'club',
            'city' => 'Cebu City',
            'province' => 'Cebu',
            'about' => 'Organizing committee behind the Cebu Community Cup and Morning Mixer sessions.',
            'experience' => 'Three seasons of community tournaments with 60+ players each.',
            'social_link' => 'https://facebook.com/cebu-cup',
            'status' => 'approved',
            'review_note' => 'Verified track record with venue partners.',
            'reviewed_by' => $this->adminId,
            'reviewed_at' => now()->subDays(15),
        ]);

        $organizerPaymentMethod = function (int $id, int $userId, string $name, string $type, ?string $accountName, ?string $accountNumber, ?string $instructions, ?string $qrImage, int $isActive, int $sortOrder): void {
            $this->put('organizer_payment_methods', ['id' => $id], [
                'user_id' => $userId,
                'name' => $name,
                'type' => $type,
                'account_name' => $accountName,
                'account_number' => $accountNumber,
                'instructions' => $instructions,
                'qr_image' => $qrImage,
                'is_active' => $isActive,
                'sort_order' => $sortOrder,
            ]);
        };
        $organizerPaymentMethod(5001, $this->users['organizer'], 'Organizer GCash', 'gcash', 'Demo Organizer', '0917-000-0400', 'Send entry fees with the tournament name.', null, 1, 1);
        $organizerPaymentMethod(5002, $this->users['organizer'], 'Organizer Maya', 'maya', 'Demo Organizer', '0918-000-0400', 'Backup channel when GCash is down.', null, 1, 2);
        $organizerPaymentMethod(5003, $this->users['organizer2'], 'Cebu Cup GCash', 'gcash', 'Cebu Community Cup', '0917-000-0401', 'Include your team name in the notes.', '/images/demo/cebu-cup-gcash.png', 1, 1);
        $organizerPaymentMethod(5004, $this->users['organizer2'], 'Cebu Cup Bank', 'bank_transfer', 'Cebu Community Cup', '9876-5432-10', 'BDO account for large group payments.', null, 1, 2);

        $this->put('user_auth_providers', ['id' => 5001], [
            'user_id' => $this->users['player'],
            'provider' => 'google',
            'provider_user_id' => 'demo-google-player-1001',
            'provider_email' => 'player@demo.courtflex.test',
            'avatar' => 'https://lh3.googleusercontent.com/demo/player.jpg',
            'token_details' => null,
        ]);
        $this->put('user_auth_providers', ['id' => 5002], [
            'user_id' => $this->users['player2'],
            'provider' => 'facebook',
            'provider_user_id' => 'demo-fb-player-2001',
            'provider_email' => 'player2@demo.courtflex.test',
            'avatar' => 'https://graph.facebook.com/demo/player2.jpg',
            'token_details' => $this->json(['expires_in' => 5184000]),
        ]);

        $backupSchedule = function (int $id, string $name, string $frequency, int $isEnabled, string $executionTime, ?int $dayOfWeek, ?int $dayOfMonth, ?int $monthOfYear, int $retentionCount, ?string $lastRunAt, ?string $nextRunAt): void {
            $this->put('database_backup_schedules', ['id' => $id], [
                'name' => $name,
                'frequency' => $frequency,
                'is_enabled' => $isEnabled,
                'execution_time' => $executionTime,
                'day_of_week' => $dayOfWeek,
                'day_of_month' => $dayOfMonth,
                'month_of_year' => $monthOfYear,
                'timezone' => 'Asia/Manila',
                'retention_count' => $retentionCount,
                'last_run_at' => $lastRunAt,
                'next_run_at' => $nextRunAt,
                'created_by' => $this->adminId,
            ]);
        };
        $backupSchedule(5001, 'Nightly safety copy', 'daily', 1, '02:00', null, null, null, 7, now()->subDay()->setTime(2, 0)->toDateTimeString(), now()->addDay()->setTime(2, 0)->toDateTimeString());
        $backupSchedule(5002, 'Sunday weekly archive', 'weekly', 1, '03:00', 0, null, null, 4, now()->subDays(7)->toDateTimeString(), now()->addDays(7)->toDateTimeString());
        $backupSchedule(5003, 'Monthly snapshot', 'monthly', 0, '04:00', null, 1, null, 6, now()->subDays(24)->toDateTimeString(), null);
        $backupSchedule(5004, 'Yearly archive', 'yearly', 1, '05:00', null, 1, 1, 3, null, now()->addYear()->setMonth(1)->setDay(2)->toDateTimeString());

        $backup = function (int $id, string $uuid, string $filename, string $originalFilename, string $backupType, string $storagePath, int $fileSize, ?string $checksum, string $status, ?string $startedAt, ?string $completedAt, ?int $durationSeconds, ?string $errorMessage, array $metadata): void {
            $this->put('database_backups', ['id' => $id], [
                'uuid' => $uuid,
                'filename' => $filename,
                'original_filename' => $originalFilename,
                'database_driver' => 'sqlite',
                'database_name' => 'database.sqlite',
                'backup_type' => $backupType,
                'storage_disk' => 'local',
                'storage_path' => $storagePath,
                'file_size' => $fileSize,
                'checksum_sha256' => $checksum,
                'status' => $status,
                'started_at' => $startedAt,
                'completed_at' => $completedAt,
                'duration_seconds' => $durationSeconds,
                'created_by' => $this->adminId,
                'error_message' => $errorMessage,
                'metadata' => $this->json($metadata),
            ]);
        };
        $backup(5001, 'demo-backup-0001', 'demo-sqlite-0001.sqlite', 'database.sqlite', 'manual', 'backups/demo-sqlite-0001.sqlite', 5242880, str_repeat('a', 64), 'completed', now()->subDays(6)->setTime(2, 0)->toDateTimeString(), now()->subDays(6)->setTime(2, 0)->addSeconds(9)->toDateTimeString(), 9, null, ['trigger' => 'schedule:daily', 'tables' => 128]);
        $backup(5002, 'demo-backup-0002', 'demo-sqlite-0002.sqlite', 'database.sqlite', 'daily', 'backups/demo-sqlite-0002.sqlite', 5373952, str_repeat('b', 64), 'completed', now()->subDay()->setTime(2, 0)->toDateTimeString(), now()->subDay()->setTime(2, 0)->addSeconds(11)->toDateTimeString(), 11, null, ['trigger' => 'schedule:daily', 'tables' => 128]);
        $backup(5003, 'demo-backup-0003', 'demo-sqlite-0003.sqlite', 'database.sqlite', 'weekly', 'backups/demo-sqlite-0003.sqlite', 5452595, str_repeat('c', 64), 'completed', now()->subDays(7)->setTime(3, 0)->toDateTimeString(), now()->subDays(7)->setTime(3, 0)->addSeconds(14)->toDateTimeString(), 14, null, ['trigger' => 'schedule:weekly', 'tables' => 128]);
        $backup(5004, 'demo-backup-0004', 'demo-sqlite-0004.sqlite', 'database.sqlite', 'manual', 'backups/demo-sqlite-0004.sqlite', 0, null, 'failed', now()->subHours(5)->toDateTimeString(), null, null, 'Disk full while streaming the sqlite journal (demo failure).', ['trigger' => 'manual', 'tables' => 128]);

        $backupAudit = function (int $id, string $uuid, string $action, int $userId, ?int $backupId, string $ipAddress, string $userAgent, array $metadata): void {
            $this->put('database_backup_audit_logs', ['id' => $id], [
                'uuid' => $uuid,
                'action' => $action,
                'user_id' => $userId,
                'database_backup_id' => $backupId,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'metadata' => $this->json($metadata),
            ]);
        };
        $backupAudit(5001, 'demo-backup-audit-0001', 'backup.scheduled', $this->adminId, 5001, '127.0.0.1', 'CourtFlex-Scheduler/1.0', ['schedule_id' => 5001]);
        $backupAudit(5002, 'demo-backup-audit-0002', 'backup.created', $this->adminId, 5002, '127.0.0.1', 'Mozilla/5.0 (demo admin)', ['schedule_id' => 5001]);
        $backupAudit(5003, 'demo-backup-audit-0003', 'backup.downloaded', $this->adminId, 5003, '127.0.0.1', 'Mozilla/5.0 (demo admin)', ['format' => 'sqlite']);
        $backupAudit(5004, 'demo-backup-audit-0004', 'backup.failed', $this->adminId, 5004, '127.0.0.1', 'CourtFlex-Scheduler/1.0', ['reason' => 'disk_full']);

        $restore = function (int $id, string $uuid, ?int $backupId, string $originalFilename, string $restoreStatus, ?string $startedAt, ?string $completedAt, ?int $durationSeconds, ?string $errorMessage, array $metadata): void {
            $this->put('database_restore_logs', ['id' => $id], [
                'uuid' => $uuid,
                'database_backup_id' => $backupId,
                'original_filename' => $originalFilename,
                'database_driver' => 'sqlite',
                'database_name' => 'database.sqlite',
                'restore_status' => $restoreStatus,
                'started_at' => $startedAt,
                'completed_at' => $completedAt,
                'duration_seconds' => $durationSeconds,
                'executed_by' => $this->adminId,
                'error_message' => $errorMessage,
                'metadata' => $this->json($metadata),
            ]);
        };
        $restore(5001, 'demo-restore-0001', 5001, 'demo-sqlite-0001.sqlite', 'completed', now()->subDays(5)->setTime(4, 0)->toDateTimeString(), now()->subDays(5)->setTime(4, 0)->addSeconds(21)->toDateTimeString(), 21, null, ['target' => 'staging', 'dry_run' => false]);
        $restore(5002, 'demo-restore-0002', 5004, 'demo-sqlite-0004.sqlite', 'failed', now()->subHours(4)->toDateTimeString(), null, null, 'Source backup incomplete; restore aborted (demo).', ['target' => 'staging', 'dry_run' => true]);

        $auditLog = function (int $id, int $tenantId, int $userId, string $action, string $entityType, int $entityId, ?array $oldValues, ?array $newValues, string $ipAddress, string $userAgent): void {
            $this->put('audit_logs', ['id' => $id], [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'old_values' => $oldValues !== null ? $this->json($oldValues) : null,
                'new_values' => $newValues !== null ? $this->json($newValues) : null,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);
        };
        $auditLog(5001, $this->arenaTenantId, $this->users['owner'], 'court.updated', 'court', $this->courts['arena1'], ['hourly_rate' => 450], ['hourly_rate' => 500], '127.0.0.1', 'Mozilla/5.0 (demo owner)');
        $auditLog(5002, $this->arenaTenantId, $this->users['frontdesk'], 'booking.confirmed', 'booking', 5001, ['status' => 'pending'], ['status' => 'confirmed'], '127.0.0.1', 'Mozilla/5.0 (demo staff)');
        $auditLog(5003, $this->arenaTenantId, $this->users['frontdesk'], 'payment.verified', 'payment', 5001, ['status' => 'pending'], ['status' => 'verified'], '127.0.0.1', 'Mozilla/5.0 (demo staff)');
        $auditLog(5004, $this->arenaTenantId, $this->users['organizer'], 'tournament.updated', 'tournament', 5001, ['status' => 'in_progress'], ['status' => 'completed'], '127.0.0.1', 'Mozilla/5.0 (demo organizer)');
        $auditLog(5005, $this->secondTenantId, $this->users['owner2'], 'club.member_joined', 'club_member', 5009, null, ['club_id' => 5001, 'user_id' => $this->users['player']], '127.0.0.1', 'Mozilla/5.0 (demo owner)');
        $auditLog(5006, $this->arenaTenantId, $this->users['owner'], 'open_play.session_published', 'open_play_session', 5001, ['status' => 'draft'], ['status' => 'published'], '127.0.0.1', 'Mozilla/5.0 (demo owner)');

        $this->put('sync_devices', ['id' => 5001], [
            'user_id' => $this->users['player'],
            'device_id' => 'cf-demo-device-5001',
            'device_name' => 'Demo Player Pixel 8',
            'platform' => 'android',
            'app_version' => '1.4.0',
            'last_seen_at' => now()->subMinutes(12),
            'revoked_at' => null,
        ]);
        $this->put('sync_devices', ['id' => 5002], [
            'user_id' => $this->users['owner'],
            'device_id' => 'cf-demo-device-5002',
            'device_name' => 'Demo Owner iPad',
            'platform' => 'ios',
            'app_version' => '1.4.0',
            'last_seen_at' => now()->subHours(3),
            'revoked_at' => null,
        ]);

        $this->put('sync_operations', ['id' => 5001], [
            'user_id' => $this->users['player'],
            'device_id' => 'cf-demo-device-5001',
            'client_operation_id' => 'demo-op-5001',
            'idempotency_key' => 'demo-idem-5001',
            'entity_type' => 'booking',
            'entity_id' => 5001,
            'client_temp_id' => 'demo-temp-booking-5001',
            'operation' => 'create',
            'base_version' => 0,
            'payload' => $this->json([
                'court_id' => $this->courts['arena1'],
                'starts_at' => now()->subDay()->setTime(18, 0)->toDateTimeString(),
                'ends_at' => now()->subDay()->setTime(20, 0)->toDateTimeString(),
                'payment_method' => 'gcash',
            ]),
            'status' => 'applied',
            'result_payload' => $this->json(['booking_id' => 5001, 'status' => 'completed']),
            'applied_at' => now()->subDays(2)->toDateTimeString(),
        ]);
        $this->put('sync_operations', ['id' => 5002], [
            'user_id' => $this->users['owner'],
            'device_id' => 'cf-demo-device-5002',
            'client_operation_id' => 'demo-op-5002',
            'idempotency_key' => 'demo-idem-5002',
            'entity_type' => 'court',
            'entity_id' => $this->courts['arena1'],
            'client_temp_id' => null,
            'operation' => 'update',
            'base_version' => 1,
            'payload' => $this->json(['hourly_rate' => 550]),
            'status' => 'failed',
            'error_code' => 'VERSION_CONFLICT',
            'error_message' => 'Court was updated by another device before this operation applied.',
        ]);

        $this->put('sync_conflicts', ['id' => 5001], [
            'user_id' => $this->users['owner'],
            'device_id' => 'cf-demo-device-5002',
            'tenant_id' => $this->arenaTenantId,
            'sync_operation_id' => 5002,
            'entity_type' => 'court',
            'entity_id' => $this->courts['arena1'],
            'reason' => 'version_mismatch',
            'local_version' => 1,
            'server_version' => 2,
            'local_payload' => $this->json(['hourly_rate' => 550]),
            'server_payload' => $this->json(['hourly_rate' => 500, 'updated_by' => $this->users['owner']]),
            'status' => 'resolved',
            'resolved_by' => $this->users['owner'],
            'resolved_at' => now()->subHours(2)->toDateTimeString(),
            'resolution_notes' => 'Kept the server rate; local edit discarded.',
        ]);
        $this->put('sync_conflicts', ['id' => 5002], [
            'user_id' => $this->users['player'],
            'device_id' => 'cf-demo-device-5001',
            'tenant_id' => $this->arenaTenantId,
            'sync_operation_id' => null,
            'entity_type' => 'booking',
            'entity_id' => 5005,
            'reason' => 'concurrent_edit',
            'local_version' => 2,
            'server_version' => 3,
            'local_payload' => $this->json(['status' => 'pending', 'hold_expires_at' => now()->addMinutes(10)->toDateTimeString()]),
            'server_payload' => $this->json(['status' => 'expired', 'hold_expires_at' => now()->subMinutes(2)->toDateTimeString()]),
            'status' => 'open',
        ]);

        $this->put('sync_uploads', ['id' => 5001], [
            'user_id' => $this->users['player'],
            'device_id' => 'cf-demo-device-5001',
            'client_upload_id' => 'demo-upload-5001',
            'idempotency_key' => 'demo-upload-idem-5001',
            'entity_type' => 'payment',
            'entity_id' => 5101,
            'original_name' => 'gcash-receipt-5101.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 245760,
            'sha256' => str_repeat('d', 64),
            'disk' => 'public',
            'storage_path' => 'uploads/payments/demo-5001.jpg',
            'status' => 'stored',
            'uploaded_at' => now()->subDays(2)->toDateTimeString(),
        ]);
        $this->put('sync_uploads', ['id' => 5002], [
            'user_id' => $this->users['owner'],
            'device_id' => 'cf-demo-device-5002',
            'client_upload_id' => 'demo-upload-5002',
            'idempotency_key' => 'demo-upload-idem-5002',
            'entity_type' => 'court_image',
            'entity_id' => 5001,
            'original_name' => 'arena-court-1-new.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 1572864,
            'sha256' => str_repeat('e', 64),
            'disk' => 'public',
            'storage_path' => 'uploads/courts/demo-5002.jpg',
            'status' => 'failed',
            'error_message' => 'Upload timed out before the final chunk (demo).',
            'uploaded_at' => now()->subHours(6)->toDateTimeString(),
        ]);

        $changeLog = function (int $sequence, string $entityType, int $entityId, int $tenantId, int $userId, string $action, int $version, array $snapshot, string $originDeviceId, string $createdAt): void {
            $this->put('sync_change_logs', ['sequence' => $sequence], [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'action' => $action,
                'version' => $version,
                'payload_snapshot' => $this->json($snapshot),
                'origin_device_id' => $originDeviceId,
                'created_at' => $createdAt,
            ]);
        };
        $changeLog(5001, 'booking', 5001, $this->arenaTenantId, $this->users['player'], 'created', 1, ['status' => 'pending', 'court_id' => $this->courts['arena1']], 'cf-demo-device-5001', now()->subDays(2)->toDateTimeString());
        $changeLog(5002, 'booking', 5001, $this->arenaTenantId, $this->users['player'], 'updated', 2, ['status' => 'completed'], 'cf-demo-device-5001', now()->subDay()->toDateTimeString());

        $this->put('sync_checkpoints', ['id' => 5001], [
            'user_id' => $this->users['player'],
            'device_id' => 'cf-demo-device-5001',
            'last_sequence' => 5002,
            'permission_version' => 1,
            'last_synced_at' => now()->subMinutes(12)->toDateTimeString(),
        ]);
        $this->put('sync_checkpoints', ['id' => 5002], [
            'user_id' => $this->users['owner'],
            'device_id' => 'cf-demo-device-5002',
            'last_sequence' => 4,
            'permission_version' => 1,
            'last_synced_at' => now()->subHours(3)->toDateTimeString(),
        ]);
    }
}
