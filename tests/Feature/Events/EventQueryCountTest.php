<?php

use App\Models\Court;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OrganizerPaymentMethod;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function listedPerson(): User
{
    $user = User::factory()->create(['account_status' => 'active']);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name]);

    return $user;
}

function queriesFor(string $url): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->getJson($url)->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

test('a session asks the database no more for twenty players than for five', function (string $page): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['automation_mode' => 'manual', 'max_participants' => 40]);
    $join = fn (int $count) => collect(range(1, $count))->each(fn () => OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'user_id' => listedPerson()->id]));
    $this->actingAs($session->host, 'sanctum');
    $url = "/api/v1/open-play/{$session->id}{$page}";

    $join(5);
    queriesFor($url);
    $few = queriesFor($url);
    $join(15);
    queriesFor($url);

    expect(queriesFor($url))->toBeLessThanOrEqual($few + 2);
})->with(['session page' => '', 'dashboard' => '/dashboard', 'leaderboard' => '/leaderboard?per_page=50', 'queue' => '/queue']);

test('a tournament page asks the database no more for twenty entries than for four', function (): void {
    $pages = collect([4, 20])->map(function (int $count): int {
        $tournament = Tournament::factory()->create(['match_type' => 'singles', 'visibility' => 'public', 'published_at' => now(), 'status' => 'upcoming']);
        collect(range(1, $count))->each(fn () => TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'user_id' => listedPerson()->id, 'status' => 'registered']));
        $this->actingAs(listedPerson(), 'sanctum');

        return queriesFor("/api/v1/tournaments/{$tournament->id}");
    });

    expect($pages[1])->toBeLessThanOrEqual($pages[0] + 2);
});

test('a list of sessions asks the database no more for ten sessions than for three', function (string $url): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $venue = Tenant::factory()->create(['status' => 'active']);
    $owner = listedPerson();
    TenantUser::factory()->create(['tenant_id' => $venue->id, 'user_id' => $owner->id, 'role_id' => Role::query()->where('name', 'owner')->value('id'), 'status' => 'active']);
    $court = Court::factory()->create(['tenant_id' => $venue->id]);
    $add = fn (int $count) => OpenPlaySession::factory()->count($count)->create([
        'tenant_id' => $venue->id, 'court_id' => $court->id, 'host_id' => $owner->id,
        'organizer_type' => 'venue', 'organizer_id' => $venue->id, 'status' => 'published', 'access' => 'public',
        'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHours(2),
    ]);
    $url = str_replace('{venue}', (string) $venue->id, $url);
    $this->actingAs($owner, 'sanctum');

    $add(3);
    queriesFor($url);
    $few = queriesFor($url);
    $add(7);
    $many = queriesFor($url);

    expect($this->getJson($url)->json('data'))->toHaveCount(10)
        ->and($many)->toBeLessThanOrEqual($few);
})->with([
    'venue sessions' => '/api/v1/organizers/venue/{venue}/sessions',
    'open play' => '/api/v1/open-play',
    'public open play' => '/api/v1/public/open-play',
]);

test('sessions on one list keep their own host, payment details and permissions', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $venue = Tenant::factory()->create(['status' => 'active']);
    $sessions = collect(['Ana', 'Ben'])->mapWithKeys(function (string $name) use ($venue): array {
        $host = listedPerson();
        $host->forceFill(['name' => $name, 'organizer_status' => 'approved'])->save();
        OrganizerPaymentMethod::query()->create(['user_id' => $host->id, 'name' => "{$name} GCash", 'type' => 'gcash', 'account_name' => $name, 'account_number' => '0917', 'is_active' => true, 'sort_order' => 1]);
        OpenPlaySession::factory()->create([
            'tenant_id' => $venue->id, 'host_id' => $host->id, 'organizer_type' => 'personal', 'organizer_id' => $host->id,
            'title' => $name, 'status' => 'published', 'access' => 'public', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
        ]);

        return [$name => $host];
    });
    $this->actingAs($sessions['Ana'], 'sanctum');

    $listed = collect($this->getJson('/api/v1/open-play')->assertOk()->json('data'))->keyBy('title');

    expect($listed)->toHaveCount(2)
        ->and($listed['Ana'])->toMatchArray(['can_manage' => true, 'can_edit' => true])
        ->and($listed['Ben'])->toMatchArray(['can_manage' => false, 'can_edit' => false])
        ->and($listed['Ana']['organizer']['name'])->toBe('Ana')
        ->and($listed['Ben']['organizer']['name'])->toBe('Ben')
        ->and(array_column($listed['Ana']['payment_channels'], 'name'))->toBe(['Ana GCash'])
        ->and(array_column($listed['Ben']['payment_channels'], 'name'))->toBe(['Ben GCash']);
});
