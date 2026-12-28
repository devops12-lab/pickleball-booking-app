<?php

use App\Models\Advertisement;
use App\Models\AppNotification;
use App\Models\Club;
use App\Models\ClubMember;
use App\Models\Court;
use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\FeedPostImage;
use App\Models\FeedReport;
use App\Models\FeedRestriction;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use App\Services\FeedService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
    Storage::fake('public');

    $this->admin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();
    $this->player = User::factory()->create(['name' => 'Pia Santos', 'account_status' => 'active']);
    $this->other = User::factory()->create(['name' => 'Omar Reyes', 'account_status' => 'active']);
    $this->venue = Tenant::factory()->create(['name' => 'Riverside Courts', 'status' => 'active']);
    $this->owner = User::factory()->create(['account_status' => 'active']);
    TenantUser::factory()->owner()->create(['tenant_id' => $this->venue->id, 'user_id' => $this->owner->id]);
});

/**
 * A post as an administrator writes it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function feedInput(array $overrides = []): array
{
    return [
        'category' => 'announcement',
        'body' => 'Courts open late this Saturday.',
        'visibility' => 'public',
        ...$overrides,
    ];
}

function feedVenueStaff(Tenant $venue, string $staffRole): User
{
    $user = User::factory()->create(['account_status' => 'active']);
    TenantUser::factory()->staff()->create(['tenant_id' => $venue->id, 'user_id' => $user->id, 'staff_role' => $staffRole]);

    return $user;
}

describe('reading', function (): void {
    test('visitors see posts for everyone, members also see posts for members', function (): void {
        FeedPost::factory()->create(['body' => 'For everyone']);
        FeedPost::factory()->create(['body' => 'For members', 'visibility' => 'members']);
        FeedPost::factory()->hidden()->create(['body' => 'Hidden']);

        $this->getJson('/api/v1/feed')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.body', 'For everyone');

        $this->actingAs($this->player)->getJson('/api/v1/feed')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.body', 'For members');
    });

    test('a club post for its members stays inside the club', function (): void {
        $club = Club::factory()->create(['status' => 'active']);
        ClubMember::factory()->create(['club_id' => $club->id, 'user_id' => $this->player->id]);
        ClubMember::factory()->create(['club_id' => $club->id, 'user_id' => $this->other->id, 'status' => 'pending']);
        $post = FeedPost::factory()->create([
            'author_type' => 'club', 'author_id' => $club->id, 'category' => 'club_update', 'visibility' => 'club',
        ]);

        $this->getJson("/api/v1/feed/{$post->id}")->assertNotFound();
        $this->actingAs($this->other)->getJson("/api/v1/feed/{$post->id}")->assertNotFound();
        $this->actingAs($this->other)->putJson("/api/v1/feed/{$post->id}/reaction")->assertNotFound();
        $this->actingAs($this->other)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Hi'])->assertNotFound();
        $this->actingAs($this->player)->getJson("/api/v1/feed/{$post->id}")->assertOk();
    });

    test('posts by suspended accounts and venues drop out of the feed', function (): void {
        FeedPost::factory()->for(User::factory()->create(['account_status' => 'suspended']))->create();
        FeedPost::factory()->forVenue(Tenant::factory()->create(['status' => 'suspended']))->create();

        $this->getJson('/api/v1/feed')->assertOk()->assertJsonCount(0, 'data');
    });

    test('pages follow each other without gaps or repeats when new posts arrive', function (): void {
        $ids = FeedPost::factory()->count(12)->create()->pluck('id')->reverse()->values();

        $first = $this->getJson('/api/v1/feed')->assertOk()->assertJsonCount(10, 'data');
        FeedPost::factory()->create();
        $second = $this->getJson('/api/v1/feed?before='.$first->json('meta.next_cursor'))->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.next_cursor', null);

        expect([...$first->json('data.*.id'), ...$second->json('data.*.id')])
            ->toBe($ids->map(fn (int $id): string => (string) $id)->all());
    });

    test('a longer page does not run more queries', function (): void {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->player)->getJson('/api/v1/feed')->assertOk();

            return count(DB::getQueryLog());
        };
        FeedPost::factory()->forVenue($this->venue)->create();
        $count();
        $withOne = $count();
        FeedPost::factory()->count(4)->create();
        FeedPost::factory()->count(4)->forVenue($this->venue)->create();

        expect($count())->toBeLessThanOrEqual($withOne + 1);
    });

    test('someone with a limited profile appears by first name only', function (): void {
        $this->player->playerProfile()->create(['display_name' => 'Pia', 'visibility' => 'private']);
        FeedPost::factory()->for($this->player)->create();

        $this->getJson('/api/v1/feed')->assertJsonPath('data.0.author.name', 'Pia')->assertJsonPath('data.0.author.profile_open', false);
    });
});

describe('posting', function (): void {
    test('signing in is required', function (): void {
        $this->postJson('/api/v1/feed', feedInput())->assertUnauthorized();
        $this->getJson('/api/v1/feed/'.FeedPost::factory()->create()->id.'/comments')->assertUnauthorized();
    });

    test('only CourtFlex administrators post: players, owners, staff and organizers are refused', function (string $who): void {
        $user = match ($who) {
            'player' => $this->player,
            'owner' => $this->owner,
            'manager' => feedVenueStaff($this->venue, 'manager'),
            default => User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved']),
        };

        $this->actingAs($user)->postJson('/api/v1/feed', feedInput())
            ->assertForbidden()
            ->assertJsonPath('message', 'Only CourtFlex administrators can post on the community feed.');
        $this->getJson('/api/v1/feed/options')->assertJsonPath('data.can_write', false)->assertJsonPath('data.identities', []);
        $this->assertDatabaseCount('feed_posts', 0);
    })->with(['player', 'owner', 'manager', 'organizer']);

    test('an admin posts as CourtFlex Official, with the app icon and without their own name', function (): void {
        config(['app.frontend_url' => 'https://courtflex.example']);

        $this->actingAs($this->admin)->postJson('/api/v1/feed', feedInput(['title' => '  Summer   league  ']))
            ->assertCreated()
            ->assertJsonPath('data.author.type', 'platform')
            ->assertJsonPath('data.author.name', 'CourtFlex Official')
            ->assertJsonPath('data.author.id', '')
            ->assertJsonPath('data.author.avatar_url', 'https://courtflex.example/icons/icon-192.png')
            ->assertJsonPath('data.author.is_official', true)
            ->assertJsonPath('data.title', 'Summer league')
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.status', 'published');

        $this->assertDatabaseHas('feed_posts', ['user_id' => $this->admin->id, 'author_type' => 'platform', 'author_id' => 0]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'feed.post_created']);
    });

    test('a system admin posts too', function (): void {
        $this->actingAs(createSysadmin())->postJson('/api/v1/feed', feedInput())->assertCreated();
    });

    test('a post needs a known type and stays public or for members', function (): void {
        $this->actingAs($this->admin);

        $this->postJson('/api/v1/feed', feedInput(['category' => 'gossip']))->assertJsonValidationErrors('category');
        $this->postJson('/api/v1/feed', feedInput(['visibility' => 'club']))->assertJsonValidationErrors('visibility');
    });

    test('a post links a court and shows its venue', function (): void {
        $court = Court::factory()->create(['tenant_id' => $this->venue->id]);
        $this->actingAs($this->admin);

        $this->postJson('/api/v1/feed', feedInput(['court_id' => 999999]))->assertJsonValidationErrors('court_id');
        $this->postJson('/api/v1/feed', feedInput(['court_id' => $court->id]))->assertCreated()
            ->assertJsonPath('data.court.id', (string) $court->id)
            ->assertJsonPath('data.venue.name', 'Riverside Courts');
    });

    test('an announcement links to its event, and the link goes when the event is cancelled', function (): void {
        $session = OpenPlaySession::factory()->published()->create(['tenant_id' => $this->venue->id, 'title' => 'Friday Dinks']);

        $id = $this->actingAs($this->admin)->postJson('/api/v1/feed', feedInput([
            'category' => 'open_play', 'event_type' => 'open_play', 'event_id' => $session->id,
        ]))->assertCreated()->assertJsonPath('data.event.title', 'Friday Dinks')->json('data.id');
        $session->forceFill(['status' => 'cancelled'])->saveQuietly();

        $this->getJson("/api/v1/feed/{$id}")->assertOk()->assertJsonPath('data.event', null);
    });

    test('a private tournament cannot be announced', function (): void {
        $private = Tournament::factory()->create(['tenant_id' => $this->venue->id, 'visibility' => 'private']);

        $this->actingAs($this->admin)->postJson('/api/v1/feed', feedInput([
            'category' => 'tournament', 'event_type' => 'tournament', 'event_id' => $private->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('event_id');
    });

    test('photos are shrunk, redrawn without camera data and stored', function (): void {
        $source = imagecreatetruecolor(2400, 1200);
        $path = tempnam(sys_get_temp_dir(), 'feed-test');
        imagejpeg($source, $path);
        // A comment block stands in for the location data a phone adds.
        $bytes = (string) file_get_contents($path);
        $secret = 'GPS 14.5995,120.9842';
        file_put_contents($path, substr($bytes, 0, 2)."\xFF\xFE".pack('n', strlen($secret) + 2).$secret.substr($bytes, 2));

        $this->actingAs($this->admin)->post('/api/v1/feed', feedInput([
            'images' => [new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true)],
        ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.images.0.width', 1600)
            ->assertJsonPath('data.images.0.height', 800);

        $stored = FeedPostImage::query()->sole()->path;
        Storage::disk('public')->assertExists($stored);
        expect(Storage::disk('public')->get($stored))->not->toContain($secret);
    });

    test('files that are not photos are refused', function (): void {
        $this->actingAs($this->admin)->post('/api/v1/feed', feedInput([
            'images' => [UploadedFile::fake()->create('script.php', 4, 'application/x-php')],
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('images.0');
        $this->assertDatabaseCount('feed_posts', 0);
    });

    test('repeats and link dumps are refused', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/feed', feedInput())->assertCreated();
        $this->postJson('/api/v1/feed', feedInput())
            ->assertJsonPath('errors.body.0', 'You just posted that.');
        $this->postJson('/api/v1/feed', feedInput(['body' => implode(' ', array_map(fn (int $n): string => "https://{$n}.test", range(1, 6)))]))
            ->assertJsonPath('errors.body.0', 'Use no more than 5 links.');
    });

    test('posting too fast is stopped', function (): void {
        $this->actingAs($this->admin);

        foreach (range(1, 3) as $number) {
            $this->postJson('/api/v1/feed', feedInput(['body' => "Post {$number}"]))->assertCreated();
        }

        $this->postJson('/api/v1/feed', feedInput(['body' => 'Post 4']))->assertTooManyRequests();
    });

    test('an admin who has not verified their email cannot post', function (): void {
        $this->admin->forceFill(['email_verified_at' => null])->save();

        $this->actingAs($this->admin)->postJson('/api/v1/feed', feedInput())->assertForbidden()
            ->assertJsonPath('message', 'Verify your email address before posting.');
    });

    test('administrators edit and delete posts, nobody else does', function (): void {
        $post = FeedPost::factory()->platform()->for($this->admin)->create();

        foreach ([$this->player, $this->owner] as $user) {
            $this->actingAs($user)->patchJson("/api/v1/feed/{$post->id}", ['body' => 'Changed'])->assertForbidden();
            $this->actingAs($user)->deleteJson("/api/v1/feed/{$post->id}")->assertForbidden();
        }

        $this->actingAs(createSysadmin())->patchJson("/api/v1/feed/{$post->id}", ['body' => 'Changed'])->assertOk()
            ->assertJsonPath('data.body', 'Changed');
        expect($post->refresh()->edited_at)->not->toBeNull();

        $this->actingAs($this->admin)->deleteJson("/api/v1/feed/{$post->id}")->assertOk();
        $this->getJson("/api/v1/feed/{$post->id}")->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'feed.post_deleted']);
    });
});

describe('reactions and comments', function (): void {
    test('liking twice counts once, and unliking twice removes once', function (): void {
        $post = FeedPost::factory()->create();
        $this->actingAs($this->other)->putJson("/api/v1/feed/{$post->id}/reaction")->assertOk();
        $this->actingAs($this->player);

        $this->putJson("/api/v1/feed/{$post->id}/reaction")->assertOk();
        $this->putJson("/api/v1/feed/{$post->id}/reaction")->assertJsonPath('data.reactions_count', 2)->assertJsonPath('data.my_reaction', 'like');
        $this->deleteJson("/api/v1/feed/{$post->id}/reaction")->assertOk();
        $this->deleteJson("/api/v1/feed/{$post->id}/reaction")->assertJsonPath('data.reactions_count', 1)->assertJsonPath('data.my_reaction', null);
    });

    test('likes from stale copies of the same post all count', function (): void {
        $post = FeedPost::factory()->create();
        $copies = [FeedPost::query()->find($post->id), FeedPost::query()->find($post->id)];

        app(FeedService::class)->react($copies[0], $this->player);
        app(FeedService::class)->react($copies[1], $this->other);

        expect($post->refresh()->reactions_count)->toBe(2);
    });

    test('a reply to a reply joins the thread and tells the person replied to', function (): void {
        $post = FeedPost::factory()->for($this->owner)->create();
        $comment = $this->actingAs($this->player)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Count me in'])->assertCreated()->json('data.id');
        $reply = $this->actingAs($this->other)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Me too', 'reply_to' => $comment])->assertCreated()->json('data.id');
        $this->actingAs($this->player)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Great', 'reply_to' => $reply])
            ->assertCreated()->assertJsonPath('data.parent_id', $comment);

        $this->getJson("/api/v1/feed/{$post->id}/comments")->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(2, 'data.0.replies');
        expect($post->refresh()->comments_count)->toBe(3)
            ->and(AppNotification::query()->where('user_id', $this->other->id)->value('type'))->toBe('feed.reply')
            ->and(AppNotification::query()->where('user_id', $this->owner->id)->where('type', 'feed.comment')->count())->toBe(3);
    });

    test('a reply must belong to the same post', function (): void {
        $elsewhere = FeedComment::factory()->create();

        $this->actingAs($this->player)
            ->postJson('/api/v1/feed/'.FeedPost::factory()->create()->id.'/comments', ['body' => 'Hi', 'reply_to' => $elsewhere->id])
            ->assertConflict();
    });

    test('people edit and delete only their own comments', function (): void {
        $comment = FeedComment::factory()->for($this->player)->create();
        FeedPost::query()->whereKey($comment->feed_post_id)->update(['comments_count' => 1]);

        $this->actingAs($this->other)->patchJson("/api/v1/feed/comments/{$comment->id}", ['body' => 'No'])->assertNotFound();
        $this->actingAs($this->other)->deleteJson("/api/v1/feed/comments/{$comment->id}")->assertNotFound();
        $this->actingAs($this->player)->patchJson("/api/v1/feed/comments/{$comment->id}", ['body' => 'Better'])->assertOk()->assertJsonPath('data.body', 'Better');
        $this->deleteJson("/api/v1/feed/comments/{$comment->id}")->assertOk();
        $this->deleteJson("/api/v1/feed/comments/{$comment->id}")->assertNotFound();

        expect($comment->refresh()->body)->toBe('')->and($comment->post->comments_count)->toBe(0);
    });

    test('a deleted comment keeps its place, without its words, while it has replies', function (): void {
        $comment = FeedComment::factory()->create(['status' => 'deleted', 'body' => '']);
        FeedComment::factory()->create(['feed_post_id' => $comment->feed_post_id, 'parent_id' => $comment->id, 'body' => 'Still here']);
        FeedComment::factory()->create(['feed_post_id' => $comment->feed_post_id, 'status' => 'hidden', 'body' => 'Bad words']);

        $this->actingAs($this->player)->getJson("/api/v1/feed/{$comment->feed_post_id}/comments")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.author', null)
            ->assertJsonPath('data.0.replies.0.body', 'Still here')
            ->assertDontSee('Bad words');
    });
});

describe('moderation', function (): void {
    test('moderation is for the Super Admin only', function (): void {
        $post = FeedPost::factory()->create();

        foreach ([$this->player, $this->owner] as $user) {
            $this->actingAs($user)->getJson('/api/v1/admin/feed/reports')->assertForbidden();
            $this->actingAs($user)->postJson("/api/v1/admin/feed/posts/{$post->id}/moderate", ['action' => 'hide', 'reason' => 'x'])->assertForbidden();
            $this->actingAs($user)->postJson('/api/v1/admin/feed/restrictions', ['user_id' => $this->other->id, 'reason' => 'x'])->assertForbidden();
        }
    });

    test('reports on one post are grouped, and one person counts once', function (): void {
        $post = FeedPost::factory()->create(['body' => 'Buy now']);
        $report = ['subject_type' => 'post', 'subject_id' => $post->id, 'reason' => 'spam'];
        $this->actingAs($this->player)->postJson('/api/v1/feed/reports', $report)->assertCreated();
        $this->postJson('/api/v1/feed/reports', $report)->assertCreated();
        $this->actingAs($this->other)->postJson('/api/v1/feed/reports', $report)->assertCreated();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/feed/reports')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reports_count', 2)
            ->assertJsonPath('data.0.subject.body', 'Buy now');
    });

    test('people cannot report themselves or posts they cannot see', function (): void {
        $post = FeedPost::factory()->create();
        $own = FeedComment::factory()->create(['feed_post_id' => $post->id, 'user_id' => $this->player->id]);
        $hidden = FeedPost::factory()->hidden()->create();

        $this->actingAs($this->player)
            ->postJson('/api/v1/feed/reports', ['subject_type' => 'comment', 'subject_id' => $own->id, 'reason' => 'spam'])
            ->assertConflict();
        $this->postJson('/api/v1/feed/reports', ['subject_type' => 'post', 'subject_id' => $hidden->id, 'reason' => 'spam'])
            ->assertNotFound();
        // Administrators manage posts instead of reporting them.
        $this->actingAs($this->admin)
            ->postJson('/api/v1/feed/reports', ['subject_type' => 'post', 'subject_id' => $post->id, 'reason' => 'spam'])
            ->assertConflict();
    });

    test('hiding a post removes it, closes its reports, tells the author and is on record', function (): void {
        $post = FeedPost::factory()->for($this->player)->create();
        FeedReport::query()->create(['user_id' => $this->other->id, 'subject_type' => 'post', 'subject_id' => $post->id, 'reason' => 'abuse', 'status' => 'open']);
        $url = "/api/v1/admin/feed/posts/{$post->id}/moderate";

        $this->actingAs($this->admin)->postJson($url, ['action' => 'hide'])->assertJsonValidationErrors('reason');
        $this->postJson($url, ['action' => 'hide', 'reason' => 'Insults another player.'])->assertOk();
        $this->postJson($url, ['action' => 'hide', 'reason' => 'Again'])->assertConflict();
        $this->getJson('/api/v1/admin/feed/history')->assertJsonPath('data.0.reason', 'Insults another player.');

        $this->actingAs($this->other)->getJson("/api/v1/feed/{$post->id}")->assertNotFound();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/feed/posts?status=hidden')
            ->assertJsonPath('data.0.hidden_reason', 'Insults another player.');
        $this->assertDatabaseHas('feed_reports', ['subject_id' => $post->id, 'status' => 'upheld', 'resolved_by' => $this->admin->id]);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->player->id, 'type' => 'feed.hidden']);

        $this->actingAs($this->admin)->postJson($url, ['action' => 'restore'])->assertOk();
        $this->actingAs($this->other)->getJson("/api/v1/feed/{$post->id}")->assertOk();
    });

    test('hiding and restoring a comment keeps the count right', function (): void {
        $comment = FeedComment::factory()->create();
        FeedPost::query()->whereKey($comment->feed_post_id)->update(['comments_count' => 1]);
        $url = "/api/v1/admin/feed/comments/{$comment->id}/moderate";
        $this->actingAs($this->admin);

        $this->postJson($url, ['action' => 'hide', 'reason' => 'Spam.'])->assertOk();
        $this->postJson($url, ['action' => 'hide', 'reason' => 'Spam.'])->assertConflict();
        expect($comment->post()->value('comments_count'))->toBe(0);

        $this->postJson($url, ['action' => 'restore'])->assertOk();
        expect($comment->post()->value('comments_count'))->toBe(1);
    });

    test('dismissed reports leave the post up', function (): void {
        $post = FeedPost::factory()->create();
        FeedReport::query()->create(['user_id' => $this->other->id, 'subject_type' => 'post', 'subject_id' => $post->id, 'reason' => 'other', 'status' => 'open']);

        $this->actingAs($this->admin)->postJson('/api/v1/admin/feed/reports/dismiss', ['subject_type' => 'post', 'subject_id' => $post->id])->assertOk();
        $this->getJson('/api/v1/admin/feed/reports')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/feed/reports?status=resolved')->assertJsonPath('data.0.reports.0.status', 'dismissed');
        $this->getJson("/api/v1/feed/{$post->id}")->assertOk();
    });

    test('a restricted person can read but not write until it is lifted or ends', function (): void {
        $post = FeedPost::factory()->create();
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/feed/restrictions', [
            'user_id' => $this->player->id, 'reason' => 'Repeated spam.', 'days' => 7,
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->player)->getJson('/api/v1/feed')->assertOk();
        $this->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Hi'])->assertForbidden();
        $this->getJson('/api/v1/feed/options')->assertJsonPath('data.can_write', false);

        $this->travel(8)->days();
        $this->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Hi'])->assertCreated();
        $this->travelBack();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/feed/restrictions/{$id}/lift")->assertOk();
        $this->actingAs($this->player)->postJson("/api/v1/feed/{$post->id}/comments", ['body' => 'Back again'])->assertCreated();
    });

    test('admins cannot be restricted', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/feed/restrictions', ['user_id' => $this->admin->id, 'reason' => 'x'])->assertConflict();
        expect(FeedRestriction::query()->count())->toBe(0);
    });
});

describe('new posts count', function (): void {
    test('the count covers posts this person can read that went live since they last opened the feed', function (): void {
        $this->player->forceFill(['feed_seen_at' => now()->subHour()])->save();
        FeedPost::factory()->platform()->create(['published_at' => now()->subDay(), 'body' => 'Seen already']);
        FeedPost::factory()->platform()->create(['body' => 'New for everyone']);
        FeedPost::factory()->platform()->create(['category' => 'advertisement', 'visibility' => 'members', 'body' => 'New ad']);
        FeedPost::factory()->platform()->create(['status' => 'draft']);
        FeedPost::factory()->platform()->hidden()->create();
        FeedPost::factory()->platform()->create(['published_at' => now()->addDay()]);
        FeedPost::factory()->platform()->create(['published_at' => now()->subMinutes(30), 'expires_at' => now()->subMinute()]);
        FeedPost::factory()->create(['user_id' => $this->player->id, 'body' => 'My own post']);
        $ad = fn (array $overrides): Advertisement => Advertisement::create([
            'title' => 'Night play', 'advertiser' => 'Metro Pickleball Club', 'image_path' => 'https://example.test/court.jpg',
            'is_active' => true, 'sort_order' => 1, 'starts_at' => now()->subMinutes(5), ...$overrides,
        ]);
        $ad([]);
        $ad(['starts_at' => now()->subDay()]);
        $ad(['is_active' => false]);

        $this->actingAs($this->player)->getJson('/api/v1/feed/unread-count')
            ->assertOk()->assertJsonPath('data.count', 3)->assertJsonPath('data.max', 99);
    });

    test('opening the feed clears the count until something new is posted', function (): void {
        FeedPost::factory()->platform()->create();
        $this->actingAs($this->player)->getJson('/api/v1/feed/unread-count')->assertJsonPath('data.count', 1);

        $this->actingAs($this->player)->postJson('/api/v1/feed/seen')->assertOk()->assertJsonPath('data.count', 0);
        $this->actingAs($this->player)->getJson('/api/v1/feed/unread-count')->assertJsonPath('data.count', 0);

        $this->travel(1)->minutes();
        FeedPost::factory()->platform()->create();
        $this->actingAs($this->player)->getJson('/api/v1/feed/unread-count')->assertJsonPath('data.count', 1);
    });

    test('someone who never opened the feed counts the last week of posts', function (): void {
        FeedPost::factory()->platform()->create(['published_at' => now()->subDays(8)]);
        FeedPost::factory()->platform()->create(['published_at' => now()->subDays(2)]);

        $this->actingAs($this->player)->getJson('/api/v1/feed/unread-count')->assertJsonPath('data.count', 1);
    });

    test('visitors have no count', function (): void {
        $this->getJson('/api/v1/feed/unread-count')->assertUnauthorized();
        $this->postJson('/api/v1/feed/seen')->assertUnauthorized();
    });
});
