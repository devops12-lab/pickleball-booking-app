<?php

use App\Models\Advertisement;
use App\Models\AppNotification;
use App\Models\FeedPost;
use App\Models\PlayerProfile;
use App\Models\Role;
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
});

function makeAdvertisement(array $overrides = []): Advertisement
{
    return Advertisement::create([
        'title' => 'Night play under the lights',
        'tagline' => 'Floodlit courts until 11 PM.',
        'advertiser' => 'Metro Pickleball Club',
        'image_path' => 'https://example.test/court.jpg',
        'link_url' => '/venues/metro-pickleball-club',
        'cta_label' => 'See court times',
        'is_active' => true,
        'sort_order' => 1,
        'starts_at' => now()->subHour(),
        'ends_at' => null,
        ...$overrides,
    ]);
}

test('the player feed lists only banners that are showing, in the set order', function (): void {
    makeAdvertisement(['title' => 'Third slot', 'sort_order' => 3]);
    makeAdvertisement(['title' => 'First slot', 'sort_order' => 1]);
    makeAdvertisement(['title' => 'Paused', 'is_active' => false]);
    makeAdvertisement(['title' => 'Scheduled', 'starts_at' => now()->addDay()]);
    makeAdvertisement(['title' => 'Ended', 'ends_at' => now()->subMinute()]);

    $response = $this->getJson('/api/v1/advertisements');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.title', 'First slot')
        ->assertJsonPath('data.1.title', 'Third slot')
        ->assertJsonPath('data.0.advertiser', 'Metro Pickleball Club');
});

test('a visitor sees banners but not their scheduling', function (): void {
    makeAdvertisement();

    $banner = $this->getJson('/api/v1/advertisements')->json('data.0');

    expect($banner)->toHaveKeys(['id', 'title', 'tagline', 'advertiser', 'image_url', 'link_url', 'cta_label'])
        ->not->toHaveKey('status');
});

test('the super admin adds a banner and it reaches the player feed', function (): void {
    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/advertisements', [
        'title' => 'New courts just opened',
        'tagline' => 'Four cushioned courts in Lapu-Lapu.',
        'advertiser' => 'The Paddle Co. Court',
        'image_url' => 'https://example.test/new-courts.jpg',
        'link_url' => '/venues/lapu-lapu-pickleball-club',
        'cta_label' => 'Book a court',
        'sort_order' => 2,
        'is_active' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.title', 'New courts just opened')
        ->assertJsonPath('data.status', 'live')
        ->assertJsonPath('data.image_url', 'https://example.test/new-courts.jpg');

    $this->getJson('/api/v1/advertisements')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'New courts just opened');
});

test('a banner needs a photo and a safe link', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/advertisements', [
            'title' => 'No photo here',
            'link_url' => 'javascript:alert(1)',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['image', 'link_url']);
});

test('pausing a banner takes it off the player feed', function (): void {
    $advertisement = makeAdvertisement();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/admin/advertisements/{$advertisement->id}", [
            'title' => $advertisement->title,
            'is_active' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'paused');

    $this->getJson('/api/v1/advertisements')->assertOk()->assertJsonCount(0, 'data');
});

test('removing a banner deletes it', function (): void {
    $advertisement = makeAdvertisement();

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/advertisements/{$advertisement->id}")
        ->assertOk();

    expect(Advertisement::query()->count())->toBe(0);
    $this->getJson('/api/v1/advertisements')->assertOk()->assertJsonCount(0, 'data');
});

test('only admins and sysadmins reach the advertisement desk', function (): void {
    $player = User::create([
        'name' => 'Pat Player',
        'email' => 'pat@courtflex.test',
        'password' => bcrypt('Password123!'),
        'account_status' => 'active',
    ]);

    $this->actingAs($player)->getJson('/api/v1/admin/advertisements')->assertForbidden();

    $sysadmin = User::factory()->create(['name' => 'Sam Sysadmin', 'account_status' => 'active']);
    $platformTenant = Tenant::query()->where('slug', 'platform-admin')->first() ?? Tenant::factory()->create(['slug' => 'platform-admin', 'status' => 'active']);
    $sysRole = Role::query()->where('name', 'sysadmin')->firstOrFail();
    TenantUser::query()->create(['tenant_id' => $platformTenant->id, 'user_id' => $sysadmin->id, 'role_id' => $sysRole->id, 'status' => 'active']);

    $this->actingAs($sysadmin)->getJson('/api/v1/admin/advertisements')->assertOk();
});

test('community feed shows only live advertisements posted as CourtFlex Official with sponsor mentions and full engagement', function (): void {
    // Non-advertisement feed post should NOT appear in Community Feed.
    FeedPost::factory()->platform()->create(['body' => 'Regular non-ad post']);

    // Create a taggable sponsor (venue owner) plus player, staff, and organizer accounts.
    $venue = Tenant::factory()->create(['name' => 'Dinks Arena', 'status' => 'active']);
    $owner = User::factory()->create(['name' => 'Olivia Owner', 'account_status' => 'active']);
    TenantUser::factory()->owner()->create(['tenant_id' => $venue->id, 'user_id' => $owner->id]);

    $staff = User::factory()->create(['name' => 'Steve Staff', 'account_status' => 'active']);
    TenantUser::factory()->staff()->create(['tenant_id' => $venue->id, 'user_id' => $staff->id, 'staff_role' => 'front_desk']);

    $organizer = User::factory()->create(['name' => 'Owen Organizer', 'account_status' => 'active', 'organizer_status' => 'approved']);
    $player = User::factory()->create(['name' => 'Pia Player', 'account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $player->id, 'display_name' => 'Pia Player', 'visibility' => 'public']);

    // Sysadmin creates a new advertisement tagging the sponsor.
    $sysadmin = User::factory()->create(['name' => 'Secret Sysadmin', 'account_status' => 'active']);
    $platformTenant = Tenant::query()->where('slug', 'platform-admin')->first() ?? Tenant::factory()->create(['slug' => 'platform-admin', 'status' => 'active']);
    $sysRole = Role::query()->where('name', 'sysadmin')->firstOrFail();
    TenantUser::query()->create(['tenant_id' => $platformTenant->id, 'user_id' => $sysadmin->id, 'role_id' => $sysRole->id, 'status' => 'active']);

    $created = $this->actingAs($sysadmin)->postJson('/api/v1/admin/advertisements', [
        'title' => 'Weekend Smash Promo',
        'body' => 'Join us this weekend for discounted courts!',
        'advertiser' => 'Dinks Arena',
        'image_url' => 'https://example.test/promo.jpg',
        'link_url' => '/venues/dinks-arena',
        'cta_label' => 'Book now',
        'is_active' => true,
        'tags' => [$owner->id],
    ])->assertCreated();

    $adId = $created->json('data.id');
    $postId = $created->json('data.feed_post_id');
    expect($postId)->not->toBeNull();
    $created->assertJsonPath('data.tags.0.name', 'Olivia Owner');

    // Tagged sponsor is notified.
    expect(AppNotification::query()->where('user_id', $owner->id)->where('type', 'feed.tagged')->count())->toBe(1);

    // Public visitor sees ONLY the advertisement in Community Feed, posted as CourtFlex Official (never sysadmin credentials).
    $feed = $this->getJson('/api/v1/feed')->assertOk()->assertJsonCount(1, 'data');
    $feed->assertJsonPath('data.0.id', $postId)
        ->assertJsonPath('data.0.title', 'Weekend Smash Promo')
        ->assertJsonPath('data.0.body', 'Join us this weekend for discounted courts!')
        ->assertJsonPath('data.0.advertiser', 'Dinks Arena')
        ->assertJsonPath('data.0.author.name', 'CourtFlex Official')
        ->assertJsonPath('data.0.author.id', '')
        ->assertJsonPath('data.0.author.is_official', true)
        ->assertJsonPath('data.0.tags.0.name', 'Olivia Owner')
        ->assertJsonPath('data.0.images.0.url', 'https://example.test/promo.jpg');

    // Players, owners, staff, and organizers can react, comment, and share.
    foreach ([$player, $owner, $staff, $organizer] as $actor) {
        $this->actingAs($actor)->putJson("/api/v1/feed/{$postId}/reaction", ['type' => 'like'])->assertOk();
        $this->actingAs($actor)->postJson("/api/v1/feed/{$postId}/comments", ['body' => "Great promo from {$actor->name}!"])->assertCreated();
        $this->actingAs($actor)->postJson("/api/v1/feed/{$postId}/shares", ['channel' => 'copy_link'])->assertOk();
    }

    $this->getJson("/api/v1/feed/{$postId}")
        ->assertOk()
        ->assertJsonPath('data.reactions_count', 4)
        ->assertJsonPath('data.comments_count', 4)
        ->assertJsonPath('data.shares_count', 4);

    // Updating the advertisement can add/update sponsor tags (works for existing/old ads too).
    $this->actingAs($this->admin)->patchJson("/api/v1/admin/advertisements/{$adId}", [
        'title' => 'Weekend Smash Promo Updated',
        'tags' => [$owner->id, $organizer->id],
    ])->assertOk()->assertJsonCount(2, 'data.tags');

    expect(AppNotification::query()->where('user_id', $organizer->id)->where('type', 'feed.tagged')->count())->toBe(1);

    // Pausing removes it from Community Feed.
    $this->actingAs($this->admin)->patchJson("/api/v1/admin/advertisements/{$adId}", [
        'title' => 'Weekend Smash Promo Updated',
        'is_active' => false,
    ])->assertOk();

    $this->getJson('/api/v1/feed')->assertOk()->assertJsonCount(0, 'data');
});
