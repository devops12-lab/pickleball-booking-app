<?php

use App\Models\AppNotification;
use App\Models\Booking;
use App\Models\Club;
use App\Models\Court;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use App\Services\OpenPlay\AutoPlanner;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->organizer = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved', 'email_verified_at' => now()]);
    $this->helper = setupPerson();
    $this->venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $this->venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila']);
    $this->courts = Court::factory()->count(2)->create(['tenant_id' => $this->venue->id, 'is_active' => true]);
    $this->owner = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create(['tenant_id' => $this->venue->id, 'user_id' => $this->owner->id, 'status' => 'active', 'role_id' => Role::query()->where('name', 'owner')->firstOrFail()->id]);
});

function setupPerson(): User
{
    $user = User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'skill_level' => 'intermediate']);

    return $user;
}

/** A session at a place that isn't on CourtFlex, hosted by the organizer. */
function setupInput(array $changes = []): array
{
    return [
        'organizer_type' => 'personal', 'organizer_id' => 0, 'title' => 'Friday dinks', 'capacity' => 16, 'fee' => '100', 'member_fee' => '100',
        'starts_at' => '2026-12-04T18:00:00+08:00', 'ends_at' => '2026-12-04T21:00:00+08:00', 'registration_deadline' => '2026-12-04T15:00:00+08:00',
        'venue_mode' => 'external',
        'external_venue' => ['name' => 'Barangay Gym', 'address' => '12 Mabini Street', 'city' => 'Marikina'],
        'external_courts' => [['name' => 'Gym A'], ['name' => 'Gym B']],
        ...$changes,
    ];
}

function venueInput(array $changes = []): array
{
    return [
        'organizer_type' => 'venue', 'organizer_id' => test()->venue->id, 'venue_id' => test()->venue->id, 'title' => 'House night', 'capacity' => 8,
        'fee' => '0', 'member_fee' => '0', 'court_ids' => test()->courts->modelKeys(),
        'starts_at' => '2026-12-04T10:00:00+08:00', 'ends_at' => '2026-12-04T12:00:00+08:00', ...$changes,
    ];
}

function setUpSession(User $as, array $input): OpenPlaySession
{
    $id = test()->actingAs($as, 'sanctum')->postJson('/api/v1/open-play', $input)->assertCreated()->json('data.id');

    return OpenPlaySession::query()->findOrFail($id);
}

function copyTo(OpenPlaySession $session, array $dates, array $more = []): TestResponse
{
    return test()->postJson("/api/v1/open-play/{$session->id}/copies", ['dates' => $dates, ...$more]);
}

function twoGroupSetup(): array
{
    return ['assignment' => 'automatic', 'allow_mixed' => false, 'groups' => [
        ['name' => 'Beginner', 'levels' => ['beginner', 'novice'], 'courts' => [1], 'target_score' => 15],
        ['name' => 'Advanced', 'levels' => ['advanced', 'pro'], 'courts' => [0]],
    ]];
}

it('saves the rules, refund policy, fewest players, score, co-hosts and groups with a new session', function (): void {
    $session = setUpSession($this->organizer, setupInput([
        'rules' => 'Bring white shoes.', 'cancellation_policy' => 'Refunds until noon.', 'min_participants' => 8,
        'target_score' => 15, 'win_by' => 1, 'co_host_ids' => [$this->helper->id], 'group_setup' => twoGroupSetup(),
    ]));

    $detail = $this->getJson("/api/v1/open-play/{$session->id}")->assertOk();
    $detail->assertJsonPath('data.rules', 'Bring white shoes.')
        ->assertJsonPath('data.cancellation_policy', 'Refunds until noon.')
        ->assertJsonPath('data.min_participants', 8)
        ->assertJsonPath('data.setup.target_score', 15)
        ->assertJsonPath('data.setup.win_by', 1)
        ->assertJsonPath('data.co_hosts.0.id', (string) $this->helper->id)
        ->assertJsonPath('data.skill_groups.groups.0.name', 'Beginner')
        ->assertJsonPath('data.skill_groups.groups.0.courts.0.name', 'Gym B')
        ->assertJsonPath('data.skill_groups.groups.1.courts.0.name', 'Gym A');
    expect(AppNotification::query()->where('user_id', $this->helper->id)->where('type', 'open_play_cohost_added')->count())->toBe(1)
        ->and(Booking::query()->count())->toBe(0);
});

it('matches groups to a venue\'s courts in the order they were chosen', function (): void {
    [$first, $second] = $this->courts->modelKeys();
    $session = setUpSession($this->owner, venueInput(['court_ids' => [$second, $first], 'group_setup' => twoGroupSetup()]));

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertJsonPath('data.skill_groups.groups.0.courts.0.id', (string) $first)
        ->assertJsonPath('data.skill_groups.groups.1.courts.0.id', (string) $second);
});

it('saves nothing when part of the setup is wrong', function (array $change, string $field): void {
    $this->actingAs($this->organizer, 'sanctum')
        ->postJson('/api/v1/open-play', setupInput($change))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(OpenPlaySession::query()->count())->toBe(0);
})->with([
    'more fewest than most players' => [['min_participants' => 17], 'min_participants'],
    'an unsupported score' => [['target_score' => 9], 'target_score'],
    'a co-host without an account' => [['co_host_ids' => [999999]], 'co_host_ids'],
    'a group on a court that was not sent' => [['group_setup' => ['groups' => [['name' => 'A', 'courts' => [7]]]]], 'groups.0.court_ids'],
    'a group without courts' => [['group_setup' => ['groups' => [['name' => 'A', 'courts' => []]]]], 'group_setup.groups.0.courts'],
]);

it('keeps what an older app does not send when a session is edited', function (): void {
    $session = setUpSession($this->organizer, setupInput([
        'rules' => 'Bring white shoes.', 'min_participants' => 8, 'target_score' => 21, 'match_format' => 'king_of_court', 'play_mode' => 'singles',
    ]));

    $this->patchJson("/api/v1/open-play/{$session->id}", ['title' => 'Renamed'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Renamed')
        ->assertJsonPath('data.rules', 'Bring white shoes.')
        ->assertJsonPath('data.min_participants', 8)
        ->assertJsonPath('data.play_mode', 'singles')
        ->assertJsonPath('data.setup.target_score', 21)
        ->assertJsonPath('data.setup.match_format', 'king_of_court');
});

it('lets a draft use a taken court, and stops it from being published', function (): void {
    setUpSession($this->owner, venueInput());
    $this->postJson('/api/v1/open-play', venueInput())->assertJsonValidationErrors('court_ids');

    $draft = setUpSession($this->owner, venueInput(['status' => 'draft']));
    $this->postJson("/api/v1/open-play/{$draft->id}/lifecycle", ['action' => 'publish'])->assertConflict();

    expect($draft->fresh()->getRawOriginal('status'))->toBe('draft');
});

it('stores a cover without the photo\'s own details, replaces it and removes it', function (): void {
    Storage::fake(config('filesystems.upload_disk', 'public'));
    $disk = Storage::disk(config('filesystems.upload_disk', 'public'));
    $session = setUpSession($this->organizer, setupInput());
    $url = "/api/v1/open-play/{$session->id}/cover";

    $this->postJson($url, ['image' => UploadedFile::fake()->image('a.jpg', 2400, 1200)])->assertOk()->assertJsonPath('data.id', (string) $session->id);
    $first = $session->fresh()->cover_path;
    $disk->assertExists($first);
    expect(getimagesizefromstring($disk->get($first))[0])->toBe(1600);

    $this->postJson($url, ['image' => UploadedFile::fake()->image('b.png', 600, 300)])->assertOk();
    $disk->assertMissing($first);

    $this->deleteJson($url)->assertOk()->assertJsonPath('data.cover_url', null);
    expect($disk->allFiles())->toBe([]);
});

it('refuses a cover that is not an image', function (): void {
    $session = setUpSession($this->organizer, setupInput());

    $this->postJson("/api/v1/open-play/{$session->id}/cover", ['image' => UploadedFile::fake()->create('a.pdf', 20, 'application/pdf')])
        ->assertJsonValidationErrors('image');
});

it('keeps a shared cover until the last session using it is deleted', function (): void {
    Storage::fake(config('filesystems.upload_disk', 'public'));
    $disk = Storage::disk(config('filesystems.upload_disk', 'public'));
    $session = setUpSession($this->organizer, setupInput());
    $this->postJson("/api/v1/open-play/{$session->id}/cover", ['image' => UploadedFile::fake()->image('a.jpg')])->assertOk();
    $copy = copyTo($session, ['2026-12-11T18:00:00+08:00'])->assertCreated()->json('data.created.0.id');
    $path = $session->fresh()->cover_path;

    $this->deleteJson("/api/v1/open-play/{$session->id}")->assertOk();
    $disk->assertExists($path);

    $this->deleteJson("/api/v1/open-play/{$copy}")->assertOk();
    $disk->assertMissing($path);
});

describe('co-hosts', function (): void {
    beforeEach(function (): void {
        $this->session = setUpSession($this->organizer, setupInput(['co_host_ids' => [$this->helper->id]]));
        $this->url = "/api/v1/open-play/{$this->session->id}";
    });

    it('lets a co-host run the session and find it in their list', function (): void {
        $player = OpenPlayParticipant::factory()->create(['open_play_session_id' => $this->session->id, 'user_id' => setupPerson()->id, 'status' => 'registered']);
        $this->actingAs($this->helper, 'sanctum');

        $this->getJson($this->url)->assertJsonPath('data.can_manage', true)->assertJsonPath('data.can_edit', false)
            ->assertJsonPath('data.can_handle_payments', false)->assertJsonPath('data.setup', null);
        $this->getJson('/api/v1/open-play?scope=hosted')->assertJsonPath('data.0.id', (string) $this->session->id);
        $this->postJson("{$this->url}/lifecycle", ['action' => 'open_check_in'])->assertOk();
        $this->postJson("{$this->url}/participants/{$player->id}/check-in")->assertOk();
        $this->postJson("{$this->url}/start")->assertOk();
    });

    it('keeps the setup, the money and the session itself with the host', function (string $method, string $path, array $body): void {
        $player = OpenPlayParticipant::factory()->create(['open_play_session_id' => $this->session->id, 'user_id' => setupPerson()->id, 'status' => 'registered', 'fee_due' => 100]);
        $this->actingAs($this->helper, 'sanctum');

        $this->json($method, $this->url.str_replace('{player}', (string) $player->id, $path), $body)->assertForbidden();

        expect($this->session->fresh())->not->toBeNull()
            ->title->toBe('Friday dinks')
            ->cohosts->toHaveCount(1)
            ->and(OpenPlaySession::query()->count())->toBe(1)
            ->and(OpenPlayFeePayment::query()->count())->toBe(0)
            ->and($this->session->fresh()->getRawOriginal('status'))->not->toBe('cancelled');
    })->with([
        'edit' => ['PATCH', '', ['title' => 'Mine now', 'fee' => '900']],
        'cancel' => ['POST', '/cancel', ['reason' => 'No']],
        'delete' => ['DELETE', '', []],
        'copy' => ['POST', '/copies', ['dates' => ['2026-12-11T18:00:00+08:00']]],
        'record a payment' => ['POST', '/participants/{player}/payments', ['amount' => '100', 'method' => 'cash']],
        'add a co-host' => ['POST', '/co-hosts', ['user_id' => 1]],
        'remove the cover' => ['DELETE', '/cover', []],
    ]);

    it('stops a co-host once the host takes them off', function (): void {
        $this->deleteJson("{$this->url}/co-hosts/{$this->helper->id}")->assertOk();

        $this->actingAs($this->helper, 'sanctum')->postJson("{$this->url}/start")->assertForbidden();
    });

    it('lets a co-host step down but not take off another one', function (): void {
        $other = setupPerson();
        $this->postJson("{$this->url}/co-hosts", ['user_id' => $other->id])->assertOk();
        $this->actingAs($this->helper, 'sanctum');

        $this->deleteJson("{$this->url}/co-hosts/{$other->id}")->assertForbidden();
        $this->deleteJson("{$this->url}/co-hosts/{$this->helper->id}")->assertOk();

        expect($this->session->cohosts()->pluck('users.id')->all())->toBe([$other->id]);
    });

    it('takes up to ten co-hosts', function (): void {
        foreach (range(2, 10) as $ignored) {
            $this->postJson("{$this->url}/co-hosts", ['user_id' => setupPerson()->id])->assertOk();
        }

        $this->postJson("{$this->url}/co-hosts", ['user_id' => setupPerson()->id])->assertJsonValidationErrors('co_host_ids');
    });
});

it('copies the setup as a draft without players, payments or results', function (): void {
    $session = setUpSession($this->organizer, setupInput([
        'rules' => 'Bring white shoes.', 'target_score' => 21, 'max_consecutive_games' => 3, 'co_host_ids' => [$this->helper->id], 'group_setup' => twoGroupSetup(),
        'playoff_config' => ['enabled' => true, 'format' => 'single_elimination', 'qualify_mode' => 'top_n', 'qualify_count' => 4],
    ]));
    OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'user_id' => setupPerson()->id]);

    $id = copyTo($session, ['2026-12-11T19:00:00+08:00'])->assertCreated()->json('data.created.0.id');
    $copy = OpenPlaySession::query()->findOrFail($id);

    expect($copy)
        ->getRawOriginal('status')->toBe('draft')
        ->rules->toBe('Bring white shoes.')
        ->max_consecutive_games->toBe(3)
        ->playoff_config->toBe($session->fresh()->playoff_config)
        ->queue_config->toBe($session->fresh()->queue_config)
        ->series_id->toBeNull()
        ->and($copy->starts_at->toIso8601String())->toBe('2026-12-11T11:00:00+00:00')
        ->and($copy->ends_at->toIso8601String())->toBe('2026-12-11T14:00:00+00:00')
        ->and($copy->registration_deadline->toIso8601String())->toBe('2026-12-11T08:00:00+00:00')
        ->and($copy->participants()->count())->toBe(0)
        ->and($copy->cohosts()->pluck('users.id')->all())->toBe([$this->helper->id])
        ->and($copy->groups()->orderBy('sort_order')->pluck('name')->all())->toBe(['Beginner', 'Advanced'])
        ->and($copy->courts()->pluck('name')->sort()->values()->all())->toBe(['Gym A', 'Gym B'])
        ->and($copy->courts()->pluck('courts.id')->intersect($session->courts()->pluck('courts.id')))->toHaveCount(0)
        ->and($copy->slug)->not->toBe($session->fresh()->slug);

    $beginner = $copy->groups()->where('name', 'Beginner')->firstOrFail();
    expect($copy->courts()->wherePivot('open_play_group_id', $beginner->id)->pluck('name')->all())->toBe(['Gym B'])
        ->and($beginner->target_score)->toBe(15);
});

it('repeats on the free dates and reports the taken one', function (): void {
    $session = setUpSession($this->owner, venueInput());
    setUpSession($this->owner, venueInput(['title' => 'Other', 'starts_at' => '2026-12-18T11:00:00+08:00', 'ends_at' => '2026-12-18T13:00:00+08:00', 'court_ids' => [$this->courts[1]->id]]));
    $dates = ['2026-12-11T10:00:00+08:00', '2026-12-18T10:00:00+08:00', '2026-12-25T10:00:00+08:00'];

    $check = $this->postJson("/api/v1/open-play/{$session->id}/copies/check", ['dates' => $dates])->assertOk();
    expect($check->json('data.*.problem'))->toBe([null, "{$this->courts[1]->name} isn't available then.", null])
        ->and(OpenPlaySession::query()->count())->toBe(2);

    $response = copyTo($session, $dates, ['status' => 'published', 'repeats' => true])->assertCreated();
    $response->assertJsonCount(2, 'data.created')->assertJsonCount(1, 'data.failed');

    $series = OpenPlaySession::query()->where('series_id', $session->fresh()->series_id)->get();
    expect($session->fresh()->series_id)->not->toBeNull()->and($series)->toHaveCount(3);
    $this->getJson("/api/v1/open-play/{$session->id}")->assertJsonCount(2, 'data.series');
});

it('keeps the dates of a series independent', function (): void {
    $session = setUpSession($this->organizer, setupInput());
    $id = copyTo($session, ['2026-12-11T18:00:00+08:00'], ['status' => 'published', 'repeats' => true])->assertCreated()->json('data.created.0.id');
    OpenPlayParticipant::factory()->create(['open_play_session_id' => $id, 'user_id' => setupPerson()->id, 'status' => 'registered']);

    $this->patchJson("/api/v1/open-play/{$session->id}", ['title' => 'Only this week'])->assertOk();
    $this->postJson("/api/v1/open-play/{$session->id}/cancel", ['reason' => 'Rain'])->assertOk();

    $other = OpenPlaySession::query()->findOrFail($id);
    expect($other->title)->toBe('Friday dinks')
        ->and($other->getRawOriginal('status'))->toBe('published')
        ->and($other->participants()->count())->toBe(1)
        ->and($session->participants()->count())->toBe(0);
});

it('hides draft dates of a series from players', function (): void {
    $session = setUpSession($this->organizer, setupInput());
    copyTo($session, ['2026-12-11T18:00:00+08:00'], ['repeats' => true])->assertCreated();
    $this->getJson("/api/v1/open-play/{$session->id}")->assertJsonCount(1, 'data.series');

    $this->actingAs(setupPerson(), 'sanctum')->getJson("/api/v1/open-play/{$session->id}")->assertJsonCount(0, 'data.series');
});

it('refuses dates that cannot be used', function (array $dates, string $field): void {
    $session = setUpSession($this->organizer, setupInput());

    copyTo($session, $dates)->assertJsonValidationErrors($field);
})->with([
    'none' => [[], 'dates'],
    'the same one twice' => [['2026-12-11T18:00:00+08:00', '2026-12-11T18:00:00+08:00'], 'dates.0'],
    'too many' => [array_map(fn (int $day): string => Carbon::parse('2026-12-05')->addDays($day)->toIso8601String(), range(1, 27)), 'dates'],
]);

it('refuses a copy in the past', function (): void {
    copyTo(setUpSession($this->organizer, setupInput()), ['2026-11-20T18:00:00+08:00'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'That time has already passed.');
});

it('keeps the whole setup of a session created offline', function (): void {
    $payload = venueInput([
        'court_ids' => array_map(strval(...), $this->courts->modelKeys()),
        'session_type' => 'open_play', 'skill_level' => 'all', 'registration_deadline' => '2026-12-04T09:00:00+08:00', 'members_only' => false,
        'rules' => 'Bring white shoes.', 'cancellation_policy' => '', 'min_participants' => null, 'target_score' => 15, 'win_by' => 1,
        'automation_mode' => 'semi_auto', 'match_format' => 'round_robin', 'min_qualifying_games' => null, 'max_qualifying_games' => null,
        'max_consecutive_games' => 2, 'min_rest_minutes' => null, 'playoff_config' => ['enabled' => false],
        'co_host_ids' => [$this->helper->id], 'group_setup' => twoGroupSetup(),
    ]);

    $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => 'tablet-1',
        'operations' => [[
            'id' => 'op-offline-setup', 'idempotency_key' => 'idem-offline-setup', 'entity_type' => 'open_play_session',
            'entity_id' => 'temp_session_1', 'operation' => 'CREATE', 'payload' => $payload,
        ]],
    ])->assertOk()->assertJsonPath('data.results.0.status', 'applied');

    $session = OpenPlaySession::query()->latest('id')->firstOrFail();
    $this->getJson("/api/v1/open-play/{$session->id}")->assertOk()
        ->assertJsonPath('data.rules', 'Bring white shoes.')
        ->assertJsonPath('data.setup.target_score', 15)
        ->assertJsonPath('data.setup.match_format', 'round_robin')
        ->assertJsonPath('data.setup.automation_mode', 'semi_auto')
        ->assertJsonPath('data.co_hosts.0.id', (string) $this->helper->id)
        ->assertJsonCount(2, 'data.skill_groups.groups');
});

test('courts are added and taken out during the session, but not one with a match on it', function (): void {
    $session = setUpSession($this->owner, venueInput());
    travelTo(Carbon::parse('2026-12-04 10:30:00', 'Asia/Manila'));
    $session->update(['status' => 'in_progress', 'match_format' => 'fair_queue', 'automation_mode' => 'full_auto']);
    OpenPlayParticipant::factory()->count(4)->waiting()->create(['open_play_session_id' => $session->id]);
    app(AutoPlanner::class)->plan($session->fresh());
    $busy = (int) $session->matches()->sole()->court_id;
    $free = $this->courts->modelKeys()[0] === $busy ? $this->courts[1]->id : $this->courts[0]->id;
    $added = Court::factory()->create(['tenant_id' => $this->venue->id, 'is_active' => true]);
    $url = "/api/v1/open-play/{$session->id}";

    $this->patchJson($url, ['court_ids' => [$free, $added->id]])->assertUnprocessable()->assertJsonValidationErrors('court_ids');
    $this->patchJson($url, ['play_mode' => 'singles'])->assertUnprocessable()->assertJsonValidationErrors('play_mode');
    $this->patchJson($url, ['court_ids' => [$busy, $added->id]])->assertOk();

    expect(collect($this->getJson("{$url}/dashboard")->assertOk()->json('data.courts'))->pluck('court_id')->all())
        ->toEqualCanonicalizing([(string) $busy, (string) $added->id]);
});

it('changes only the part that was sent', function (array $change, array $alsoChanges = []): void {
    $club = Club::factory()->create(['creator_id' => $this->organizer->id]);
    $session = setUpSession($this->organizer, setupInput([
        'organizer_type' => 'community', 'organizer_id' => $club->id, 'members_only' => true, 'member_fee' => '50', 'rules' => 'White shoes.',
        'min_participants' => 8, 'target_score' => 15, 'win_by' => 1, 'team_mode' => 'fixed_partners', 'match_format' => 'fair_queue',
        'playoff_config' => ['enabled' => true, 'qualify_count' => 8], 'group_setup' => twoGroupSetup(),
    ]));
    $saved = fn (): array => Arr::except($session->fresh()->getAttributes(), ['updated_at']);
    $before = $saved();

    $this->patchJson("/api/v1/open-play/{$session->id}", $change)->assertOk();

    expect(array_keys(array_diff_assoc($saved(), $before)))->toEqualCanonicalizing([...$alsoChanges])
        ->and($session->groups()->count())->toBe(2)
        ->and($session->courts()->count())->toBe(2);
})->with([
    'name' => [['title' => 'Saturday dinks'], ['title']],
    'players' => [['capacity' => 20], ['max_participants']],
    'time, and sign-ups close as long before it' => [['starts_at' => '2026-12-05T08:00:00+08:00', 'ends_at' => '2026-12-05T11:00:00+08:00'], ['starts_at', 'ends_at', 'registration_deadline']],
    'a lower fee, for members too' => [['fee' => '30'], ['fee', 'member_fee']],
    'way to play' => [['play_mode' => 'singles', 'team_mode' => 'ad_hoc', 'match_format' => 'round_robin'], ['play_mode', 'team_mode', 'match_format']],
    'bracket' => [['playoff_config' => ['enabled' => false]], ['playoff_config']],
]);

it('tells everyone how the session is played', function (array $setup, bool $byLevel, ?array $bracket): void {
    $session = setUpSession($this->organizer, setupInput([
        'target_score' => 15, 'win_by' => 1, 'match_format' => 'winners_stay', 'visibility' => 'public', 'status' => 'published', ...$setup,
    ]));

    $data = $this->actingAs(User::factory()->create(), 'sanctum')->getJson("/api/v1/open-play/{$session->id}")->assertOk()->json('data');

    expect($data['setup'])->toBeNull()
        ->and($data['game'])->toBe([
            'match_format' => 'winners_stay', 'target_score' => 15, 'win_by' => 1, 'time_limit_minutes' => null,
            'max_wins' => 3, 'by_level' => $byLevel,
            'levels' => $byLevel ? [['name' => 'Beginner', 'courts' => ['Gym B']], ['name' => 'Advanced', 'courts' => ['Gym A']]] : [],
            'bracket' => $bracket,
        ]);
})->with([
    'no bracket' => [['playoff_config' => ['enabled' => false]], false, null],
    'top 4 teams' => [['playoff_config' => ['enabled' => true, 'qualify_mode' => 'top_n', 'qualify_count' => 8]], false, ['players' => 8, 'straight' => false, 'games' => null]],
    'everyone' => [['playoff_config' => ['enabled' => true, 'qualify_mode' => 'all_checked_in']], false, ['players' => null, 'straight' => false, 'games' => null]],
    'courts by level' => [['group_setup' => twoGroupSetup()], true, null],
]);
