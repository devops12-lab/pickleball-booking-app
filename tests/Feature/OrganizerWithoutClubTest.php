<?php

use App\Models\Court;
use App\Models\CourtOperatingHour;
use App\Models\Facility;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VenueProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->venue = Tenant::create([
        'name' => 'Open Court Manila',
        'slug' => 'open-court-manila',
        'business_email' => 'hello@opencourt.test',
        'status' => 'active',
    ]);

    VenueProfile::create([
        'tenant_id' => $this->venue->id,
        'address' => '1 Court Street',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'latitude' => 14.6,
        'longitude' => 121.0,
        'timezone' => 'Asia/Manila',
        'status' => 'active',
        'settings' => ['allow_player_open_play' => true],
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->venue->id,
        'name' => 'Open Court Arena',
        'slug' => 'open-court-arena',
        'address' => '1 Court Street',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'tenant_id' => $this->venue->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'hourly_rate' => 400,
        'is_active' => true,
    ]);

    foreach (range(0, 6) as $weekday) {
        CourtOperatingHour::create([
            'court_id' => $this->court->id,
            'day_of_week' => $weekday,
            'open_time' => '00:00:00',
            'close_time' => '24:00:00',
            'is_closed' => false,
        ]);
    }

    $this->organizer = User::create([
        'name' => 'Solo Organizer',
        'email' => 'solo@organizer.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
    ]);
});

test('an organizer with no club hosts open play under their own name', function (): void {
    $starts = Carbon::now('Asia/Manila')->addDays(2)->setTime(18, 0)->toIso8601String();
    $ends = Carbon::now('Asia/Manila')->addDays(2)->setTime(20, 0)->toIso8601String();
    bookCourt($this->organizer, $this->court, $starts, $ends);

    $this->actingAs($this->organizer)
        ->postJson('/api/v1/open-play', [
            'organizer_type' => 'personal',
            'organizer_id' => (string) $this->organizer->id,
            'venue_id' => (string) $this->venue->id,
            'court_ids' => [(string) $this->court->id],
            'title' => 'Friday Night Dinks',
            'description' => 'Casual games for everyone.',
            'session_type' => 'open_play',
            'skill_level' => 'all',
            'starts_at' => $starts,
            'ends_at' => $ends,
            'registration_deadline' => $starts,
            'capacity' => 12,
            'fee' => '150',
            'member_fee' => '150',
            'members_only' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.organizer.type', 'personal')
        ->assertJsonPath('data.organizer.name', 'Solo Organizer')
        ->assertJsonPath('data.venue.id', (string) $this->venue->id)
        ->assertJsonPath('data.can_manage', true);
});

test('an organizer with no club runs a tournament under their own name', function (): void {
    $this->actingAs($this->organizer)
        ->getJson('/api/v1/tournaments/hosting-options')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'personal')
        ->assertJsonPath('data.0.name', 'Solo Organizer')
        ->assertJsonPath('data.0.venue_id', null);

    $starts = Carbon::now('Asia/Manila')->addDays(7)->setTime(8, 0)->toIso8601String();
    $closes = Carbon::now('Asia/Manila')->addDays(5)->setTime(20, 0)->toIso8601String();
    bookCourt($this->organizer, $this->court, $starts, Carbon::parse($starts)->addHours(8));

    $this->actingAs($this->organizer)
        ->postJson('/api/v1/tournaments', [
            'host' => ['type' => 'personal', 'id' => (string) $this->organizer->id],
            'name' => 'Solo Open Doubles',
            'description' => 'One day of doubles.',
            'match_type' => 'doubles',
            'format' => 'single_elimination',
            'game' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'side_out'],
            'venue_id' => (string) $this->venue->id,
            'court_ids' => [(string) $this->court->id],
            'starts_at' => $starts,
            'registration_closes_at' => $closes,
            'capacity' => 8,
            'entry_fee' => '0',
            'pools' => null,
        ])
        ->assertCreated()
        ->assertJsonPath('data.host.type', 'personal')
        ->assertJsonPath('data.host.name', 'Solo Organizer')
        ->assertJsonPath('data.can_manage', true);
});
