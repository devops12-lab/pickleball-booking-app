<?php

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Club;
use App\Models\Court;
use App\Models\GeoLocation;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use App\Models\UserSuspension;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
    $this->admin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();
    $this->plan = SubscriptionPlan::query()->firstOrCreate(['slug' => 'starter'], [
        'name' => 'Starter', 'price' => 999, 'billing_interval' => 'monthly',
        'max_courts' => 3, 'max_staff' => 5, 'features' => ['guest_booking'], 'is_active' => true,
    ]);
});

function directoryPlayer(string $name, array $attributes = []): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active', ...$attributes]);
    PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $name, 'visibility' => 'public']);

    return $user;
}

function directoryOwner(string $name, string $venue, ?SubscriptionPlan $plan = null, string $status = 'trialing'): array
{
    $owner = User::factory()->create(['name' => $name, 'account_status' => 'active']);
    $tenant = Tenant::factory()->create(['name' => $venue, 'status' => 'active']);
    TenantUser::factory()->owner()->create(['tenant_id' => $tenant->id, 'user_id' => $owner->id]);

    if ($plan !== null) {
        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id, 'subscription_plan_id' => $plan->id, 'billing_interval' => 'month',
            'status' => $status, 'starts_at' => now()->subDays(5), 'trial_ends_at' => now()->addDays(9),
            'current_period_end' => now()->addDays(9),
        ]);
    }

    return [$owner, $tenant];
}

function directory(object $test, array $query): array
{
    return $test->actingAs($test->admin)->getJson('/api/v1/admin/users?'.http_build_query($query))->assertOk()->json();
}

describe('tabs', function (): void {
    test('each tab lists its own kind of account, and admins are on none', function (): void {
        $player = directoryPlayer('Pia Player');
        [$owner] = directoryOwner('Olga Owner', 'Riverside Courts');
        $organizer = User::factory()->create(['name' => 'Oscar Organizer', 'account_status' => 'active', 'organizer_status' => 'approved']);
        User::factory()->create(['name' => 'Gone Player', 'account_status' => 'deleted']);

        $names = fn (string $tab): array => collect(directory($this, ['tab' => $tab])['data'])->pluck('name')->all();

        expect($names('players'))->toBe(['Pia Player'])
            ->and($names('owners'))->toBe(['Olga Owner'])
            ->and($names('organizers'))->toBe(['Oscar Organizer']);
    });

    test('owners show each venue plan and their staff, and staff are never listed as owners', function (): void {
        [$owner, $venue] = directoryOwner('Olga Owner', 'Riverside Courts', $this->plan);
        Court::factory()->count(2)->create(['tenant_id' => $venue->id]);
        $staff = User::factory()->create(['name' => 'Sam Staff', 'account_status' => 'active']);
        TenantUser::factory()->staff()->create(['tenant_id' => $venue->id, 'user_id' => $staff->id, 'staff_role' => 'frontdesk']);

        $rows = directory($this, ['tab' => 'owners'])['data'];

        expect(collect($rows)->pluck('name')->all())->toBe(['Olga Owner'])
            ->and($rows[0]['totals'])->toBe(['venues' => 1, 'courts' => 2, 'staff' => 1])
            ->and($rows[0]['staff'][0])->toMatchArray(['name' => 'Sam Staff', 'staff_role' => 'frontdesk'])
            ->and($rows[0]['venues'][0]['subscription'])->toMatchArray([
                'status' => 'trialing',
                'billing_interval' => 'month',
                'days_left' => 9,
                'renews' => true,
            ])
            ->and($rows[0]['venues'][0]['subscription']['plan']['name'])->toBe($this->plan->name);
    });

    test('organizers show their organization and running events, with no plan', function (): void {
        $organizer = User::factory()->create(['name' => 'Oscar Organizer', 'account_status' => 'active', 'organizer_status' => 'approved']);
        Club::factory()->create(['creator_id' => $organizer->id, 'name' => 'Weekend Warriors', 'status' => 'active']);
        OpenPlaySession::factory()->published()->create(['host_id' => $organizer->id, 'ends_at' => now()->addDay()]);
        OpenPlaySession::factory()->completed()->create(['host_id' => $organizer->id]);
        Tournament::factory()->create(['organizer_id' => $organizer->id]);

        $row = directory($this, ['tab' => 'organizers'])['data'][0];

        expect($row)->toMatchArray([
            'organization' => 'Weekend Warriors',
            'events' => ['total' => 3, 'active_open_play' => 1, 'active_tournaments' => 1],
            'subscription' => null,
        ]);
    });
});

describe('search, filters, sorting and pages', function (): void {
    test('pages come from the database, 20 at a time', function (): void {
        foreach (range(1, 23) as $n) {
            directoryPlayer(sprintf('Player %02d', $n));
        }

        $first = directory($this, ['tab' => 'players']);
        $second = directory($this, ['tab' => 'players', 'page' => 2]);

        expect($first['meta'])->toMatchArray(['page' => 1, 'pages' => 2, 'total' => 23])
            ->and(count($first['data']))->toBe(20)
            ->and(collect($second['data'])->pluck('name')->all())->toBe(['Player 21', 'Player 22', 'Player 23']);
    });

    test('search, status, verification and dates narrow the list', function (): void {
        directoryPlayer('Ana Cruz', ['email' => 'ana@example.test', 'created_at' => '2026-11-01 10:00:00']);
        $unverified = directoryPlayer('Ben Reyes', ['email_verified_at' => null, 'created_at' => '2026-12-01 10:00:00']);
        $suspended = directoryPlayer('Cara Lim');
        UserSuspension::query()->create(['user_id' => $suspended->id, 'suspended_by' => $this->admin->id, 'reason' => 'Repeated no-shows', 'suspended_at' => now()]);

        $names = fn (array $query): array => collect(directory($this, ['tab' => 'players', ...$query])['data'])->pluck('name')->all();

        expect($names(['q' => 'ANA@']))->toBe(['Ana Cruz'])
            ->and($names(['status' => 'suspended']))->toBe(['Cara Lim'])
            ->and($names(['status' => 'unverified']))->toBe(['Ben Reyes'])
            ->and($names(['verified' => 'no']))->toBe(['Ben Reyes'])
            ->and($names(['registered_from' => '2026-11-15', 'registered_to' => '2026-12-15']))->toBe(['Ben Reyes']);
    });

    test('players filter by place and club, owners by plan and subscription status', function (): void {
        GeoLocation::query()->insert([
            ['id' => 'c-pasig', 'code' => '1', 'name' => 'Pasig', 'parent_id' => null, 'level' => 'city'],
            ['id' => 'b-kapitolyo', 'code' => '2', 'name' => 'Kapitolyo', 'parent_id' => 'c-pasig', 'level' => 'barangay'],
        ]);
        $local = directoryPlayer('Lia Local');
        $local->playerProfile->update(['barangay_id' => 'b-kapitolyo']);
        directoryPlayer('Far Away');
        $club = Club::factory()->create(['name' => 'Weekend Warriors', 'status' => 'active']);
        $club->members()->create(['user_id' => $local->id, 'role' => 'member', 'status' => 'active']);
        directoryOwner('Paying Owner', 'Paid Courts', $this->plan, 'active');
        directoryOwner('Trial Owner', 'Trial Courts', $this->plan, 'trialing');
        directoryOwner('No Plan Owner', 'Free Courts');

        $names = fn (array $query): array => collect(directory($this, $query)['data'])->pluck('name')->all();

        expect($names(['tab' => 'players', 'location' => 'pasig']))->toBe(['Lia Local'])
            ->and($names(['tab' => 'players', 'club' => 'warriors']))->toBe(['Lia Local'])
            ->and($names(['tab' => 'owners', 'subscription_status' => 'active']))->toBe(['Paying Owner'])
            ->and($names(['tab' => 'owners', 'plan' => 'starter']))->toBe(['Paying Owner', 'Trial Owner'])
            ->and($names(['tab' => 'owners', 'club' => 'free']))->toBe(['No Plan Owner']);
    });

    test('each player row shows their city and province, with real numeric place codes', function (): void {
        // PSGC codes are digits. Keys like these once got renumbered and lost.
        GeoLocation::query()->insert([
            ['id' => '1300000000', 'code' => '1300000000', 'name' => 'Philippines', 'parent_id' => null, 'level' => 'country'],
            ['id' => '1300000001', 'code' => '1300000001', 'name' => 'NCR', 'parent_id' => '1300000000', 'level' => 'region'],
            ['id' => '1381500000', 'code' => '1381500000', 'name' => 'Metro Manila', 'parent_id' => '1300000001', 'level' => 'province'],
            ['id' => '1381700000', 'code' => '1381700000', 'name' => 'Pasig', 'parent_id' => '1381500000', 'level' => 'city'],
            ['id' => '1381701000', 'code' => '1381701000', 'name' => 'Kapitolyo', 'parent_id' => '1381700000', 'level' => 'barangay'],
        ]);
        directoryPlayer('Lia Local')->playerProfile->update(['barangay_id' => '1381701000']);

        expect(collect(directory($this, ['tab' => 'players'])['data'])->firstWhere('name', 'Lia Local')['location'])
            ->toBe('Pasig, Metro Manila');
    });

    test('sorting by last active puts people who never came back last', function (): void {
        directoryPlayer('Never Seen');
        directoryPlayer('Seen Yesterday', ['last_active_at' => now()->subDay()]);
        directoryPlayer('Seen Today', ['last_active_at' => now()]);

        expect(collect(directory($this, ['tab' => 'players', 'sort' => 'last_active'])['data'])->pluck('name')->all())
            ->toBe(['Seen Today', 'Seen Yesterday', 'Never Seen']);
    });

    test('a page of owners costs the same queries however many venues and staff it has', function (): void {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            directory($this, ['tab' => 'owners']);

            return count(DB::getQueryLog());
        };

        foreach (range(1, 2) as $n) {
            directoryOwner("Owner {$n}", "Venue {$n}", $this->plan);
        }
        $few = $count();

        foreach (range(3, 12) as $n) {
            [, $venue] = directoryOwner("Owner {$n}", "Venue {$n}", $this->plan);
            TenantUser::factory()->staff()->create(['tenant_id' => $venue->id, 'user_id' => User::factory()->create()->id]);
        }

        expect($count())->toBeLessThanOrEqual($few + 2);
    });

    test('only Admins see the lists, and bad filters are refused', function (): void {
        $player = directoryPlayer('Pia Player');

        $this->actingAs($player)->getJson('/api/v1/admin/users?tab=players')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/users?tab=staffers')->assertJsonValidationErrors('tab');
        $this->getJson('/api/v1/admin/users?tab=players&registered_from=2026-12-10&registered_to=2026-12-01')
            ->assertJsonValidationErrors('registered_to');
        // The list without tabs still answers for older admin apps.
        expect($this->getJson('/api/v1/admin/users')->assertOk()->json('data'))->toBeArray();
    });
});

describe('account details', function (): void {
    test('a player shows their ranking, bookings and events', function (): void {
        $player = directoryPlayer('Pia Player');
        PlayerStatistic::query()->create(['user_id' => $player->id, 'current_rating' => 1216, 'singles_rating' => 1216, 'singles_matches' => 2, 'singles_wins' => 2]);
        $court = Court::factory()->create();
        Booking::factory()->create(['user_id' => $player->id, 'court_id' => $court->id, 'tenant_id' => $court->tenant_id]);

        $activity = $this->actingAs($this->admin)->getJson("/api/v1/admin/users/{$player->id}")->assertOk()->json('data.activity');

        expect($activity['player']['ratings']['singles'])->toMatchArray(['rating' => 1216, 'matches' => 2, 'status' => 'ranked'])
            ->and($activity['player']['ratings']['doubles']['status'])->toBe('unranked')
            ->and($activity['player']['bookings'])->toHaveCount(1)
            ->and($activity['player'])->toHaveKeys(['matches', 'rating_history', 'open_play', 'tournaments']);
    });

    test('an owner shows each venue plan with its features and payments, a staff member their owner', function (): void {
        [$owner, $venue] = directoryOwner('Olga Owner', 'Riverside Courts', $this->plan, 'active');
        SubscriptionInvoice::query()->create([
            'tenant_id' => $venue->id, 'tenant_subscription_id' => $venue->subscription->id, 'invoice_number' => 'INV-1',
            'amount' => 999, 'status' => 'paid', 'paid_at' => now()->subDay(), 'payment_reference' => 'GC-123',
        ]);
        $staff = User::factory()->create(['name' => 'Sam Staff', 'account_status' => 'active']);
        TenantUser::factory()->staff()->create(['tenant_id' => $venue->id, 'user_id' => $staff->id, 'staff_role' => 'manager']);

        $venues = $this->actingAs($this->admin)->getJson("/api/v1/admin/users/{$owner->id}")->json('data.activity.owned_venues');
        $places = $this->getJson("/api/v1/admin/users/{$staff->id}")->json('data.activity.staff_at');

        expect($venues[0]['payments'][0])->toMatchArray(['status' => 'paid', 'payment_reference' => 'GC-123'])
            ->and($venues[0]['plan_features']['name'] ?? $venues[0]['plan_features']['code'] ?? null)->not->toBeNull()
            ->and($venues[0]['subscription']['last_paid_at'])->not->toBeNull()
            ->and($places[0])->toMatchArray(['staff_role' => 'manager', 'owner' => ['id' => (string) $owner->id, 'name' => 'Olga Owner']]);
    });

    test('an Admin confirms an email address once, with a reason on record', function (): void {
        $player = directoryPlayer('Ben Reyes', ['email_verified_at' => null]);
        $url = "/api/v1/admin/users/{$player->id}/verify";
        $this->actingAs($this->admin);

        $this->postJson($url, ['reason' => 'short'])->assertJsonValidationErrors('reason');
        $this->postJson($url, ['reason' => 'Confirmed by phone call'])->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson($url, ['reason' => 'Confirmed by phone call'])->assertConflict();

        expect($player->fresh()->email_verified_at)->not->toBeNull()
            ->and(AuditLog::query()->where('action', 'user.email_verified')->exists())->toBeTrue();
        $this->postJson('/api/v1/admin/users/'.createSysadmin()->id.'/verify', ['reason' => 'Confirmed by phone call'])->assertForbidden();
    });
});

test('signing in and using the app records when someone was last active, at most every few minutes', function (): void {
    Cache::flush();
    $player = directoryPlayer('Pia Player');

    $this->actingAs($player)->getJson('/api/v1/notifications')->assertOk();
    $first = $player->fresh()->last_active_at;
    expect($first)->not->toBeNull();

    $this->travel(2)->minutes();
    $this->getJson('/api/v1/notifications')->assertOk();
    expect($player->fresh()->last_active_at->equalTo($first))->toBeTrue();

    $this->travel(4)->minutes();
    $this->getJson('/api/v1/notifications')->assertOk();
    expect($player->fresh()->last_active_at->greaterThan($first))->toBeTrue();
});
