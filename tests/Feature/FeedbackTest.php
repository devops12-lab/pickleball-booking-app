<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
    Storage::fake('local');
    Storage::fake('public');

    $this->admin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();
    $this->player = feedbackPlayer('Pia Santos');
});

function feedbackPlayer(string $name): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $name, 'visibility' => 'public']);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function feedbackInput(array $overrides = []): array
{
    return [
        'category' => 'bug',
        'subject' => 'Booking page froze',
        'message' => 'The page stopped responding after I picked a court.',
        'rating' => 3,
        'module_reference' => '/courts/7',
        'app_version' => '2026.12.24',
        'platform' => 'pwa',
        ...$overrides,
    ];
}

function screenshot(): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'shot');
    imagepng(imagecreatetruecolor(400, 300), $path);

    return new UploadedFile($path, 'shot.png', 'image/png', null, true);
}

describe('sending feedback', function (): void {
    test('a player sends feedback with a screenshot, kept on the private disk', function (): void {
        $response = $this->actingAs($this->player)
            ->post('/api/v1/feedback', feedbackInput(['screenshots' => [screenshot()]]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.history.0.status', 'new');

        $feedback = Feedback::query()->sole();
        $file = FeedbackAttachment::query()->sole();

        expect($feedback)->toMatchArray(['submitter_role' => 'player', 'platform' => 'pwa', 'module_reference' => '/courts/7', 'priority' => 'normal'])
            ->and($response->json('data.attachments.0.url'))->toBe("/api/v1/feedback/attachments/{$file->id}")
            ->and(array_keys($response->json('data')))->not->toContain('priority')
            ->and(array_keys($response->json('data')))->not->toContain('notes');
        Storage::disk('local')->assertExists($file->path);
        Storage::disk('public')->assertMissing($file->path);
    });

    test('the sender is thanked once and the Admins are told, without a flood', function (): void {
        $this->actingAs($this->player)->postJson('/api/v1/feedback', feedbackInput())->assertCreated();
        $this->postJson('/api/v1/feedback', feedbackInput(['subject' => 'Another thing']))->assertCreated();

        expect(AppNotification::query()->where('user_id', $this->player->id)->where('type', 'feedback.received')->count())->toBe(2)
            // The second arrived while the first notice was still unread.
            ->and(AppNotification::query()->where('user_id', $this->admin->id)->where('type', 'feedback.new')->count())->toBe(1);

        $this->travel(11)->minutes();
        $this->postJson('/api/v1/feedback', feedbackInput(['subject' => 'Third thing']))->assertCreated();
        expect(AppNotification::query()->where('user_id', $this->admin->id)->where('type', 'feedback.new')->count())->toBe(2);
    });

    test('feedback must be complete, and screenshots must be images', function (): void {
        $this->actingAs($this->player);

        $this->postJson('/api/v1/feedback', feedbackInput(['category' => 'gossip', 'rating' => 6, 'subject' => '']))
            ->assertJsonValidationErrors(['category', 'rating', 'subject']);
        $this->post('/api/v1/feedback', feedbackInput(['screenshots' => [UploadedFile::fake()->create('virus.php', 4, 'application/x-php')]]), ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('screenshots.0');
        $this->post('/api/v1/feedback', feedbackInput(['screenshots' => [screenshot(), screenshot(), screenshot(), screenshot()]]), ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('screenshots');
        expect(Feedback::query()->count())->toBe(0);
    });

    test('owners, staff and organizers send it in their role, Admins and visitors cannot', function (): void {
        $venue = Tenant::factory()->create(['status' => 'active']);
        $owner = User::factory()->create(['account_status' => 'active']);
        TenantUser::factory()->owner()->create(['tenant_id' => $venue->id, 'user_id' => $owner->id]);
        $organizer = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved']);

        $this->actingAs($owner)->postJson('/api/v1/feedback', feedbackInput())->assertCreated();
        $this->postJson('/api/v1/feedback', feedbackInput(['as' => 'player', 'subject' => 'As a player']))->assertJsonValidationErrors('as');
        $this->actingAs($organizer)->postJson('/api/v1/feedback', feedbackInput())->assertCreated();

        expect(Feedback::query()->orderBy('id')->pluck('submitter_role')->all())->toBe(['owner', 'organizer']);

        $this->actingAs($this->admin)->postJson('/api/v1/feedback', feedbackInput())->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/feedback', feedbackInput())->assertUnauthorized();
    });

    test('sending too often is stopped', function (): void {
        $this->actingAs($this->player);

        foreach (range(1, 5) as $n) {
            $this->postJson('/api/v1/feedback', feedbackInput(['subject' => "Note {$n}"]))->assertCreated();
        }

        $this->postJson('/api/v1/feedback', feedbackInput(['subject' => 'Note 6']))->assertTooManyRequests();
    });
});

describe('privacy', function (): void {
    test('people see only their own feedback, never the Admin notes', function (): void {
        $mine = Feedback::factory()->for($this->player)->create();
        $theirs = Feedback::factory()->create();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/feedback/{$mine->id}/notes", ['body' => 'Probably a caching bug.'])->assertCreated();

        $list = $this->actingAs($this->player)->getJson('/api/v1/feedback')->assertOk();
        expect(collect($list->json('data'))->pluck('id')->all())->toBe([(string) $mine->id])
            ->and($list->json('meta.roles'))->toBe(['player'])
            ->and(json_encode($list->json()))->not->toContain('caching bug');

        $this->getJson("/api/v1/feedback/{$theirs->id}")->assertNotFound();
        $this->getJson("/api/v1/feedback/{$mine->id}")->assertOk()->assertJsonMissingPath('data.notes');
    });

    test('a screenshot opens for its sender and Admins only, and is never cached', function (): void {
        $this->actingAs($this->player)->post('/api/v1/feedback', feedbackInput(['screenshots' => [screenshot()]]), ['Accept' => 'application/json'])->assertCreated();
        $url = '/api/v1/feedback/attachments/'.FeedbackAttachment::query()->sole()->id;

        $response = $this->get($url)->assertOk();
        expect($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->get('Content-Type'))->toStartWith('image/');

        $this->actingAs($this->admin)->get($url)->assertOk();
        $this->actingAs(feedbackPlayer('Omar Reyes'))->getJson($url)->assertNotFound();
    });

    test('only Admins open the inbox', function (): void {
        Feedback::factory()->create();

        $this->actingAs($this->player)->getJson('/api/v1/admin/feedback')->assertForbidden();
        $this->actingAs($this->player)->getJson('/api/v1/admin/feedback/summary')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/feedback')->assertOk()->assertJsonCount(1, 'data');
    });
});

describe('the Admin inbox', function (): void {
    test('totals count each status and category, with the average rating', function (): void {
        Feedback::factory()->create(['status' => 'new', 'category' => 'bug', 'rating' => 2]);
        Feedback::factory()->create(['status' => 'new', 'category' => 'bug', 'rating' => 4]);
        Feedback::factory()->resolved()->create(['category' => 'feature', 'rating' => null]);
        Feedback::factory()->create(['archived_at' => now(), 'rating' => 1]);

        $summary = $this->actingAs($this->admin)->getJson('/api/v1/admin/feedback/summary')->assertOk()->json('data');

        expect($summary)->toMatchArray(['total' => 3, 'average_rating' => 3, 'rated' => 2])
            ->and($summary['by_status'])->toMatchArray(['new' => 2, 'resolved' => 1, 'under_review' => 0])
            ->and($summary['by_category'])->toMatchArray(['bug' => 2, 'feature' => 1]);
    });

    test('search and filters narrow the list, and archived feedback stays out unless asked for', function (): void {
        $owner = User::factory()->create(['name' => 'Olga Owner']);
        Feedback::factory()->create(['subject' => 'Court lights', 'category' => 'booking', 'submitter_role' => 'owner', 'user_id' => $owner->id, 'priority' => 'high', 'rating' => 5]);
        Feedback::factory()->create(['subject' => 'Ranking looks off', 'category' => 'ranking', 'created_at' => '2026-11-01 10:00:00']);
        Feedback::factory()->create(['subject' => 'Old', 'archived_at' => now()]);
        $this->actingAs($this->admin);

        $subjects = fn (string $query): array => collect($this->getJson('/api/v1/admin/feedback?'.$query)->assertOk()->json('data'))->pluck('subject')->all();

        expect($subjects('q=olga'))->toBe(['Court lights'])
            ->and($subjects('category=ranking'))->toBe(['Ranking looks off'])
            ->and($subjects('role=owner&priority=high&rating=5'))->toBe(['Court lights'])
            ->and($subjects('from=2026-10-30&to=2026-11-02'))->toBe(['Ranking looks off'])
            ->and($subjects('archived=only'))->toBe(['Old'])
            ->and(count($subjects('')))->toBe(2);
    });

    test('Admins move feedback through the workflow, and the sender hears once when it is resolved', function (): void {
        $feedback = Feedback::factory()->for($this->player)->create();
        $url = "/api/v1/admin/feedback/{$feedback->id}";
        $this->actingAs($this->admin);

        $this->patchJson($url, ['status' => 'under_review', 'priority' => 'high', 'assigned_to' => $this->admin->id])->assertOk()
            ->assertJsonPath('data.assignee.id', (string) $this->admin->id);
        $this->patchJson($url, ['status' => 'resolved'])->assertOk()->assertJsonPath('data.resolved_by.id', (string) $this->admin->id);
        $this->patchJson($url, ['status' => 'resolved'])->assertOk();
        $this->patchJson($url, ['assigned_to' => $this->player->id])->assertJsonValidationErrors('assigned_to');

        $history = $this->getJson($url)->json('data.history');
        expect(collect($history)->pluck('to')->all())->toBe(['under_review', 'resolved'])
            ->and(AppNotification::query()->where('user_id', $this->player->id)->where('type', 'feedback.resolved')->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'feedback.updated')->count())->toBe(2);

        // The sender sees the steps, not who took them.
        $mine = $this->actingAs($this->player)->getJson("/api/v1/feedback/{$feedback->id}")->json('data');
        expect(collect($mine['history'])->pluck('status')->all())->toBe(['under_review', 'resolved'])
            ->and($mine['history'][0])->not->toHaveKey('by');
    });

    test('archiving takes feedback out of the inbox and the totals', function (): void {
        $feedback = Feedback::factory()->create();
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/feedback/{$feedback->id}", ['archived' => true])->assertOk()->assertJsonPath('data.archived', true);

        $this->getJson('/api/v1/admin/feedback')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/feedback/summary')->assertJsonPath('data.total', 0);
    });
});
