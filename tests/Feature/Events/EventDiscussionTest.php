<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\EventMessage;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\EventVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function talker(string $name): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active', 'email_verified_at' => now()]);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $name, 'visibility' => 'public']);

    return $user;
}

/** @return array{session: OpenPlaySession, host: User, ana: User, ben: User, url: string} */
function talkingSession(): array
{
    [$host, $ana, $ben] = [talker('Host One'), talker('Ana Cruz'), talker('Ben Reyes')];
    $session = OpenPlaySession::factory()->create([
        'organizer_type' => 'personal', 'organizer_id' => $host->id, 'host_id' => $host->id,
        'title' => 'Friday dinks', 'status' => 'published',
    ]);

    foreach ([$ana, $ben] as $player) {
        OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'user_id' => $player->id, 'status' => 'registered']);
    }

    return ['session' => $session, 'host' => $host, 'ana' => $ana, 'ben' => $ben, 'url' => "/api/v1/events/open_play/{$session->id}"];
}

it('counts what each player has not read yet', function (): void {
    ['ana' => $ana, 'ben' => $ben, 'url' => $url] = talkingSession();
    $first = $this->actingAs($ana, 'sanctum')->postJson("{$url}/messages", ['body' => 'Who brings balls?'])->assertCreated()->json('data.id');
    $second = $this->postJson("{$url}/messages", ['body' => 'I have six'])->assertCreated()->json('data.id');

    // Your own words are never news to you.
    $this->getJson("{$url}/messages")->assertOk()->assertJsonPath('meta.unread', 0)->assertJsonPath('data.0.is_mine', true);

    $this->actingAs($ben, 'sanctum')->getJson("{$url}/messages")
        ->assertOk()
        ->assertJsonPath('meta.unread', 2)
        ->assertJsonPath('data.0.body', 'I have six')
        ->assertJsonPath('data.0.author.name', 'Ana Cruz');
    $this->postJson("{$url}/messages/read", ['message_id' => $second])->assertOk();
    // An older tab reports later and changes nothing.
    $this->postJson("{$url}/messages/read", ['message_id' => $first])->assertOk();
    $this->getJson("{$url}/messages")->assertJsonPath('meta.unread', 0);
});

it('shows people outside the event its announcements only', function (): void {
    ['host' => $host, 'ana' => $ana, 'url' => $url] = talkingSession();
    $this->actingAs($ana, 'sanctum')->postJson("{$url}/messages", ['body' => 'My number is private'])->assertCreated();
    $this->actingAs($host, 'sanctum')->postJson("{$url}/messages", ['body' => 'Doors open at 5', 'kind' => 'announcement'])->assertCreated();

    $response = $this->actingAs(talker('Visitor'), 'sanctum')->getJson("{$url}/messages")->assertOk()
        ->assertJsonPath('meta.is_member', false)
        ->assertJsonPath('meta.unread', 1);
    expect(array_column($response->json('data'), 'body'))->toBe(['Doors open at 5']);
    $this->postJson("{$url}/messages", ['body' => 'Hello'])->assertForbidden();
});

it('asks visitors to sign in', function (): void {
    ['url' => $url] = talkingSession();

    $this->getJson("{$url}/messages")->assertUnauthorized();
});

it('tells every player about an announcement once, and nobody else', function (): void {
    ['host' => $host, 'ana' => $ana, 'ben' => $ben, 'session' => $session, 'url' => $url] = talkingSession();
    $this->actingAs($host, 'sanctum')->postJson("{$url}/messages", ['body' => 'Bring water', 'kind' => 'announcement'])->assertCreated();

    $notices = AppNotification::query()->where('type', 'event_announcement')->get();
    expect($notices->pluck('user_id')->sort()->values()->all())->toBe([$ana->id, $ben->id])
        ->and($notices->first()->body)->toBe('Bring water')
        ->and($notices->first()->about)->toBe(['event_type' => 'open_play', 'event_id' => (string) $session->id]);
    $this->actingAs($ana, 'sanctum')->postJson("{$url}/messages", ['body' => 'Me too', 'kind' => 'announcement'])->assertForbidden();
});

it('lets a host hide a message and bring it back, on the record', function (): void {
    ['host' => $host, 'ana' => $ana, 'ben' => $ben, 'url' => $url] = talkingSession();
    $id = $this->actingAs($ana, 'sanctum')->postJson("{$url}/messages", ['body' => 'Rude words'])->json('data.id');

    $this->actingAs($ben, 'sanctum')->deleteJson("{$url}/messages/{$id}")->assertForbidden();
    $this->actingAs($host, 'sanctum')->deleteJson("{$url}/messages/{$id}", ['reason' => 'Be kind'])->assertOk();

    $this->actingAs($ben, 'sanctum')->getJson("{$url}/messages")->assertJsonPath('data.0.body', null)->assertJsonPath('meta.unread', 0);
    $this->actingAs($ana, 'sanctum')->getJson("{$url}/messages")->assertJsonPath('data.0.hidden_reason', 'Be kind');
    $this->postJson("{$url}/messages/{$id}/restore")->assertForbidden();
    $this->actingAs($host, 'sanctum')->postJson("{$url}/messages/{$id}/restore")->assertOk();
    $this->actingAs($ben, 'sanctum')->getJson("{$url}/messages")->assertJsonPath('data.0.body', 'Rude words');
    expect(AuditLog::query()->whereIn('action', ['event.message.hidden', 'event.message.restored'])->count())->toBe(2);
});

it('stops a muted player writing but not reading', function (): void {
    ['host' => $host, 'ana' => $ana, 'url' => $url] = talkingSession();

    $this->actingAs($host, 'sanctum')->putJson("{$url}/muted/{$ana->id}")->assertOk();
    $this->putJson("{$url}/muted/{$host->id}")->assertConflict();
    $this->actingAs($ana, 'sanctum')->postJson("{$url}/messages", ['body' => 'Hi'])->assertForbidden();
    $this->getJson("{$url}/messages")->assertOk()->assertJsonPath('meta.can_post', false);

    $this->actingAs($host, 'sanctum')->deleteJson("{$url}/muted/{$ana->id}")->assertOk();
    $this->actingAs($ana, 'sanctum')->postJson("{$url}/messages", ['body' => 'Hi'])->assertCreated();
});

it('never opens a message through another event', function (): void {
    $one = talkingSession();
    $two = talkingSession();
    $id = $this->actingAs($one['ana'], 'sanctum')->postJson("{$one['url']}/messages", ['body' => 'Here'])->json('data.id');

    $this->actingAs($two['host'], 'sanctum')->deleteJson("{$two['url']}/messages/{$id}")->assertNotFound();
    expect(EventMessage::query()->find($id)->status)->toBe('visible');
});

it('pages older messages', function (): void {
    ['session' => $session, 'ana' => $ana, 'url' => $url] = talkingSession();

    foreach (range(1, 32) as $number) {
        EventMessage::query()->create(['event_type' => 'open_play', 'event_id' => $session->id, 'user_id' => $ana->id, 'body' => "Line {$number}"]);
    }

    $first = $this->actingAs($ana, 'sanctum')->getJson("{$url}/messages")->assertOk();
    $older = $this->getJson("{$url}/messages?before={$first->json('meta.next_before')}")->assertOk();

    expect($first->json('data'))->toHaveCount(30)
        ->and(array_column($older->json('data'), 'body'))->toBe(['Line 2', 'Line 1'])
        ->and($older->json('meta.next_before'))->toBeNull();
});

it('tells players once when the time changes or the event is cancelled', function (): void {
    ['session' => $session, 'host' => $host, 'ana' => $ana] = talkingSession();
    $this->actingAs($host, 'sanctum');
    $session->update(['starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(20)->addHours(2)]);
    $session->update(['title' => 'Friday night dinks']);

    expect(AppNotification::query()->where('user_id', $ana->id)->pluck('type')->all())->toBe(['event_changed']);

    $this->postJson("/api/v1/open-play/{$session->id}/cancel", ['reason' => 'Heavy rain'])->assertOk();

    $notice = AppNotification::query()->where('user_id', $ana->id)->where('type', 'event_cancelled')->sole();
    expect($notice->body)->toContain('Heavy rain')
        ->and(AppNotification::query()->where('user_id', $host->id)->count())->toBe(0)
        ->and(EventMessage::query()->where('kind', 'update')->count())->toBe(2);
});

it('tells both partners when a tournament is cancelled', function (): void {
    [$host, $ana, $ben] = [talker('Host One'), talker('Ana Cruz'), talker('Ben Reyes')];
    $tournament = Tournament::factory()->create(['status' => 'registration']);
    TenantUser::query()->create([
        'tenant_id' => $tournament->tenant_id,
        'user_id' => $host->id,
        'role_id' => Role::query()->firstOrCreate(['name' => 'owner'], ['label' => 'Owner'])->id,
        'status' => 'active',
    ]);
    TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'user_id' => $ana->id, 'partner_id' => $ben->id, 'status' => 'registered']);

    $this->actingAs($host, 'sanctum')->postJson("/api/v1/tournaments/{$tournament->slug}/cancel", ['reason' => 'The venue is closed'])->assertOk();

    expect(AppNotification::query()->where('type', 'event_cancelled')->pluck('user_id')->sort()->values()->all())->toBe([$ana->id, $ben->id]);
});

it('keeps a private event\'s discussion away from someone who left it', function (): void {
    ['session' => $session, 'ana' => $ana, 'url' => $url] = talkingSession();
    EventVisibility::change($session, 'private');
    $session->participants()->where('user_id', $ana->id)->update(['status' => 'cancelled']);

    $this->actingAs($ana, 'sanctum')->getJson("{$url}/messages")->assertNotFound();
});
