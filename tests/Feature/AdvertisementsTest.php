<?php

use App\Models\Advertisement;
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

test('only the super admin reaches the advertisement desk', function (): void {
    $player = User::create([
        'name' => 'Pat Player',
        'email' => 'pat@courtflex.test',
        'password' => bcrypt('Password123!'),
        'account_status' => 'active',
    ]);

    $this->actingAs($player)->getJson('/api/v1/admin/advertisements')->assertForbidden();
});
