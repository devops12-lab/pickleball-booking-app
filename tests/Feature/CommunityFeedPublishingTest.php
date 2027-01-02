<?php

use App\Models\AppNotification;
use App\Models\FeedPost;
use App\Models\FeedPostTag;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->admin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();
    $this->player = taggablePlayer('Pia Santos');
});

function taggablePlayer(string $name, string $visibility = 'public'): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $name, 'visibility' => $visibility]);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function announcement(array $overrides = []): array
{
    return [
        'category' => 'announcement',
        'title' => 'Summer league',
        'body' => 'Sign-ups open Monday.',
        'visibility' => 'public',
        ...$overrides,
    ];
}

function tagNotices(User $user): int
{
    return AppNotification::query()->where('user_id', $user->id)->where('type', 'feed.tagged')->count();
}

describe('drafts, schedules and expiry', function (): void {
    test('a draft stays out of the feed and tells nobody until it is published', function (): void {
        $id = $this->actingAs($this->admin)
            ->postJson('/api/v1/feed', announcement(['status' => 'draft', 'tags' => [$this->player->id]]))
            ->assertCreated()
            ->assertJsonPath('data.display_status', 'draft')
            ->json('data.id');

        $this->actingAs($this->player)->getJson('/api/v1/feed')->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/feed/{$id}")->assertNotFound();
        expect(tagNotices($this->player))->toBe(0);

        $this->actingAs($this->admin)->patchJson("/api/v1/feed/{$id}", ['status' => 'published'])
            ->assertOk()
            ->assertJsonPath('data.display_status', 'published');

        expect(tagNotices($this->player))->toBe(1);
        $this->actingAs($this->player)->getJson('/api/v1/feed')->assertJsonCount(1, 'data');

        $notice = AppNotification::query()->where('user_id', $this->player->id)->sole();
        expect($notice->title)->toBe('You were mentioned in a CourtFlex post')
            ->and($notice->body)->toBe('CourtFlex Official tagged you in "Summer league".')
            ->and($notice->link)->toBe(FeedPost::query()->findOrFail($id)->publicPath());
    });

    test('a scheduled post goes live at its time and tells its tags then', function (): void {
        $id = $this->actingAs($this->admin)
            ->postJson('/api/v1/feed', announcement(['publish_at' => now()->addHour()->toIso8601String(), 'tags' => [$this->player->id]]))
            ->assertCreated()
            ->assertJsonPath('message', 'Post scheduled.')
            ->assertJsonPath('data.display_status', 'scheduled')
            ->json('data.id');

        $this->artisan('feed:notify-tags')->assertSuccessful();
        expect(tagNotices($this->player))->toBe(0);
        $this->actingAs($this->player)->getJson("/api/v1/feed/{$id}")->assertNotFound();

        $this->travel(61)->minutes();
        $this->artisan('feed:notify-tags')->expectsOutputToContain('Notified 1 tagged person')->assertSuccessful();
        $this->artisan('feed:notify-tags')->expectsOutputToContain('Notified 0 tagged people')->assertSuccessful();

        expect(tagNotices($this->player))->toBe(1);
        $this->getJson("/api/v1/feed/{$id}")->assertOk();
    });

    test('an expired or archived post leaves the feed but stays in the admin list', function (): void {
        $expiring = FeedPost::factory()->platform()->create(['expires_at' => now()->addMinutes(30)]);
        $archived = FeedPost::factory()->platform()->create(['status' => 'archived']);

        $this->getJson('/api/v1/feed')->assertJsonCount(1, 'data');
        $this->travel(31)->minutes();
        $this->getJson('/api/v1/feed')->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/feed/{$archived->id}")->assertNotFound();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/feed/posts?status=expired')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $expiring->id)
            ->assertJsonPath('data.0.display_status', 'expired');
        $this->getJson('/api/v1/admin/feed/posts?status=archived')->assertJsonPath('data.0.id', (string) $archived->id);
    });

    test('a post must end after it goes live', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/feed', announcement([
            'publish_at' => now()->addDays(2)->toIso8601String(),
            'expires_at' => now()->addDay()->toIso8601String(),
        ]))->assertJsonValidationErrors('expires_at');
    });

    test('pinned posts lead the first page by priority and never repeat', function (): void {
        $older = FeedPost::factory()->platform()->count(12)->create();
        $low = FeedPost::factory()->platform()->create(['is_pinned' => true, 'priority' => 1, 'title' => 'Low']);
        $high = FeedPost::factory()->platform()->create(['is_pinned' => true, 'priority' => 9, 'title' => 'High']);

        $first = $this->getJson('/api/v1/feed')->assertOk();
        expect(collect($first->json('data'))->take(2)->pluck('id')->all())->toBe([(string) $high->id, (string) $low->id])
            ->and($first->json('data.0.is_pinned'))->toBeTrue();

        $second = $this->getJson('/api/v1/feed?before='.$first->json('meta.next_cursor'))->assertOk();
        $seen = collect($first->json('data'))->concat($second->json('data'))->pluck('id');

        expect($seen->duplicates())->toBeEmpty()
            ->and($seen->count())->toBe(14)
            ->and($seen->sort()->values()->all())->toBe($older->pluck('id')->concat([$low->id, $high->id])->map(fn ($id) => (string) $id)->sort()->values()->all());
    });
});

describe('buttons and labels', function (): void {
    test('a button needs a safe link and reads "Learn more" without a label', function (): void {
        $this->actingAs($this->admin);

        $this->postJson('/api/v1/feed', announcement(['cta_url' => 'javascript:alert(1)']))->assertJsonValidationErrors('cta_url');
        $this->postJson('/api/v1/feed', announcement(['cta_url' => 'http://example.test']))->assertJsonValidationErrors('cta_url');

        $this->postJson('/api/v1/feed', announcement(['cta_url' => '/tournaments/summer-open', 'is_sponsored' => true]))
            ->assertCreated()
            ->assertJsonPath('data.cta', ['label' => 'Learn more', 'url' => '/tournaments/summer-open'])
            ->assertJsonPath('data.is_sponsored', true);
    });
});

describe('tagging', function (): void {
    test('the search finds players, owners and organizers, and shows nothing private', function (): void {
        $venue = Tenant::factory()->create(['name' => 'Riverside Courts', 'status' => 'active']);
        $owner = User::factory()->create(['name' => 'Pia Owner', 'account_status' => 'active']);
        TenantUser::factory()->owner()->create(['tenant_id' => $venue->id, 'user_id' => $owner->id]);
        $organizer = User::factory()->create(['name' => 'Pia Organizer', 'account_status' => 'active', 'organizer_status' => 'approved']);
        taggablePlayer('Pia Private', 'private');
        User::factory()->create(['name' => 'Pia Suspended', 'account_status' => 'suspended']);
        createSystemAdmin('pia-admin@courtflex.test', 'Pia Admin');

        $people = collect($this->actingAs($this->admin)->getJson('/api/v1/feed/people?q=pia')->assertOk()->json('data'));

        expect($people->pluck('name')->sort()->values()->all())->toBe(['Pia Organizer', 'Pia Owner', 'Pia Santos'])
            ->and($people->firstWhere('name', 'Pia Owner'))->toMatchArray(['role' => 'owner', 'affiliation' => 'Riverside Courts'])
            ->and($people->firstWhere('name', 'Pia Organizer')['role'])->toBe('organizer')
            ->and($people->firstWhere('name', 'Pia Santos')['link'])->toBe($this->player->publicPath())
            ->and(array_keys($people->first()))->not->toContain('email')
            ->and(array_keys($people->first()))->not->toContain('phone');

        // Only administrators can search.
        $this->actingAs($owner)->getJson('/api/v1/feed/people?q=pia')->assertForbidden();
    });

    test('people who cannot be tagged are refused', function (): void {
        $private = taggablePlayer('Hidden Player', 'private');

        $this->actingAs($this->admin)->postJson('/api/v1/feed', announcement(['tags' => [$private->id]]))
            ->assertJsonValidationErrors('tags');
        $this->postJson('/api/v1/feed', announcement(['tags' => [$this->admin->id]]))->assertJsonValidationErrors('tags');
        $this->postJson('/api/v1/feed', announcement(['tags' => [$this->player->id, $this->player->id]]))->assertJsonValidationErrors('tags.0');
    });

    test('tagged people show on the post and are told once, however often it is saved', function (): void {
        $other = taggablePlayer('Omar Reyes');
        $id = $this->actingAs($this->admin)->postJson('/api/v1/feed', announcement(['tags' => [$this->player->id]]))
            ->assertCreated()
            ->assertJsonPath('data.tags.0.name', 'Pia Santos')
            ->assertJsonPath('data.tags.0.role', 'player')
            ->json('data.id');

        $this->patchJson("/api/v1/feed/{$id}", ['tags' => [$this->player->id], 'body' => 'Updated'])->assertOk();
        $this->patchJson("/api/v1/feed/{$id}", ['tags' => [$this->player->id, $other->id]])->assertOk()
            ->assertJsonCount(2, 'data.tags');

        expect(tagNotices($this->player))->toBe(1)
            ->and(tagNotices($other))->toBe(1);

        $this->patchJson("/api/v1/feed/{$id}", ['tags' => []])->assertOk()->assertJsonCount(0, 'data.tags');
        expect(FeedPostTag::query()->count())->toBe(0);
    });

    test('a person who switched off platform notices is not told', function (): void {
        $preferences = array_fill_keys(['matches', 'tournaments', 'bookings', 'clubs', 'friends'], ['in_app' => true, 'email' => false]);
        $this->actingAs($this->player)->putJson('/api/v1/notification-preferences', [
            ...$preferences,
            'platform' => ['in_app' => false, 'email' => false],
        ])->assertOk();

        $this->actingAs($this->admin)->postJson('/api/v1/feed', announcement(['tags' => [$this->player->id]]))->assertCreated();

        expect(tagNotices($this->player))->toBe(0);
    });
});

describe('reactions, shares and comments', function (): void {
    test('people pick one of four reactions and can change it without counting twice', function (): void {
        $post = FeedPost::factory()->platform()->create();
        $other = taggablePlayer('Omar Reyes');
        $this->actingAs($other)->putJson("/api/v1/feed/{$post->id}/reaction", ['type' => 'celebrate'])->assertOk();
        $this->actingAs($this->player);

        $this->putJson("/api/v1/feed/{$post->id}/reaction", ['type' => 'love'])->assertOk();
        $this->putJson("/api/v1/feed/{$post->id}/reaction", ['type' => 'support'])
            ->assertJsonPath('data.reactions_count', 2)
            ->assertJsonPath('data.my_reaction', 'support')
            ->assertJsonPath('data.reaction_counts', ['like' => 0, 'love' => 0, 'celebrate' => 1, 'support' => 1]);
        $this->putJson("/api/v1/feed/{$post->id}/reaction", ['type' => 'angry'])->assertJsonValidationErrors('type');

        $this->getJson("/api/v1/feed/{$post->id}")->assertJsonPath('data.reaction_counts.support', 1);
    });

    test('a share counts once per person, and only for live posts', function (): void {
        $post = FeedPost::factory()->platform()->create();
        $draft = FeedPost::factory()->platform()->create(['status' => 'draft']);

        $this->postJson("/api/v1/feed/{$post->id}/shares", ['channel' => 'copy_link'])->assertUnauthorized();

        $this->actingAs($this->player)->postJson("/api/v1/feed/{$post->id}/shares", ['channel' => 'native'])
            ->assertOk()->assertJsonPath('data.shares_count', 1);
        $this->postJson("/api/v1/feed/{$post->id}/shares", ['channel' => 'facebook'])->assertJsonPath('data.shares_count', 1);
        $this->postJson("/api/v1/feed/{$post->id}/shares", ['channel' => 'carrier_pigeon'])->assertJsonValidationErrors('channel');
        $this->postJson("/api/v1/feed/{$draft->id}/shares", ['channel' => 'native'])->assertNotFound();
    });

    test('a members-only post opened from a shared link needs an account', function (): void {
        $post = FeedPost::factory()->platform()->create(['visibility' => 'members']);

        $this->getJson("/api/v1/feed/{$post->id}")->assertNotFound();
        $this->actingAs($this->player)->getJson("/api/v1/feed/{$post->id}")->assertOk();
    });

    test('administrators comment and reply as CourtFlex Official, never under their own name', function (): void {
        $sysadmin = createSysadmin();
        $post = FeedPost::factory()->platform()->create();
        $question = $this->actingAs($this->player)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'What time?'])
            ->assertCreated()->assertJsonPath('data.author.is_official', false)->json('data.id');

        foreach ([$this->admin, $sysadmin] as $staff) {
            $reply = $this->actingAs($staff)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Six in the evening.', 'reply_to' => (int) $question])
                ->assertCreated()
                ->assertJsonPath('data.author.name', 'CourtFlex Official')
                ->assertJsonPath('data.author.id', '')
                ->assertJsonPath('data.author.is_official', true)
                ->assertJsonPath('data.is_mine', true);

            expect($reply->getContent())->not->toContain($staff->name);
        }

        $this->actingAs($this->player)->getJson("/api/v1/feed/{$post->id}/comments")->assertOk()
            ->assertJsonPath('data.0.replies.0.author.name', 'CourtFlex Official')
            ->assertJsonPath('data.0.replies.0.is_mine', false);
        expect(AppNotification::query()->where('user_id', $this->player->id)->where('type', 'feed.reply')->pluck('title')->unique()->all())
            ->toBe(['CourtFlex Official replied to your comment']);
    });

    test('a player name shows with every word capitalized, as stored names stay as typed', function (): void {
        $post = FeedPost::factory()->platform()->create();
        $this->player->forceFill(['name' => 'pia dela santos'])->save();
        $this->player->playerProfile()->updateOrCreate([], ['display_name' => 'pia dela santos']);

        $this->actingAs($this->player)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Count me in.'])
            ->assertCreated()->assertJsonPath('data.author.name', 'Pia Dela Santos');
        $this->actingAs($this->player)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.name', 'Pia Dela Santos');
        $this->assertDatabaseHas('users', ['id' => $this->player->id, 'name' => 'pia dela santos']);
    });
});

describe('management access', function (): void {
    test('system admins run the feed alongside admins, nobody else does', function (): void {
        $sysadmin = createSysadmin();
        $owner = User::factory()->create(['account_status' => 'active']);
        TenantUser::factory()->owner()->create(['tenant_id' => Tenant::factory()->create()->id, 'user_id' => $owner->id]);

        $this->actingAs($sysadmin)->getJson('/api/v1/admin/feed/posts')->assertOk();
        $this->actingAs($sysadmin)->getJson('/api/v1/admin/feed/reports')->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/admin/feed/posts')->assertForbidden();
        $this->actingAs($this->player)->getJson('/api/v1/admin/feed/posts')->assertForbidden();
    });
});
