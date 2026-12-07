<?php

use App\Models\Club;
use App\Models\ClubMember;
use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->ownerRole = Role::where('name', 'owner')->first();
    $this->staffRole = Role::where('name', 'staff')->first();
    $this->playerRole = Role::where('name', 'player')->first();
    $this->clubManagerRole = Role::where('name', 'organizer')->first();

    // 1. Tenant
    $this->tenant = Tenant::create([
        'name' => 'Metro Arena Club',
        'slug' => 'metro-arena-club',
        'business_email' => 'contact@metroarena.test',
        'status' => 'active',
    ]);

    // 2. Owner
    $this->owner = User::create([
        'name' => 'Olivia Owner',
        'email' => 'olivia@metroarena.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'role_id' => $this->ownerRole->id,
        'status' => 'active',
    ]);

    // 3. Facility & Courts
    $this->facility = Facility::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Metro Center Austin',
        'slug' => 'metro-center-austin',
        'address' => '100 Austin Way',
        'city' => 'Austin',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'facility_id' => $this->facility->id,
        'tenant_id' => $this->tenant->id,
        'name' => 'Center Court 1',
        'hourly_rate' => 500.00,
        'is_active' => true,
    ]);

    // 4. Player
    $this->player = User::create([
        'name' => 'Pete Player',
        'email' => 'pete@player.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    // 5. Club
    $this->club = Club::create([
        'tenant_id' => $this->tenant->id,
        'creator_id' => $this->owner->id,
        'name' => 'Austin Dinkers',
        'slug' => 'austin-dinkers',
        'privacy' => 'public',
        'max_members' => 30,
    ]);
    ClubMember::create([
        'club_id' => $this->club->id,
        'user_id' => $this->owner->id,
        'role' => 'manager',
        'status' => 'active',
    ]);
    ClubMember::create([
        'club_id' => $this->club->id,
        'user_id' => $this->player->id,
        'role' => 'member',
        'status' => 'active',
    ]);

    // 6. Tournament
    $this->tournament = Tournament::create([
        'tenant_id' => $this->tenant->id,
        'organizer_id' => $this->owner->id,
        'name' => 'Lone Star Pickleball Open',
        'slug' => 'lone-star-open-2026',
        'format' => 'single_elimination',
        'starts_at' => now()->addWeek(),
        'ends_at' => now()->addWeek()->addDays(2),
        'status' => 'upcoming',
    ]);
});

describe('Slug & ID Route Model Binding Audit', function (): void {
    test('public facility resolves by slug and numeric ID', function (): void {
        // By Slug
        $responseSlug = $this->getJson("/api/v1/public/facilities/{$this->facility->slug}");
        $responseSlug->assertOk()
            ->assertJsonPath('data.id', $this->facility->id)
            ->assertJsonPath('data.name', 'Metro Center Austin');

        // By ID
        $responseId = $this->getJson("/api/v1/public/facilities/{$this->facility->id}");
        $responseId->assertOk()
            ->assertJsonPath('data.id', $this->facility->id);
    });

    test('public club resolves by slug and numeric ID', function (): void {
        // By Slug
        $responseSlug = $this->getJson("/api/v1/public/clubs/{$this->club->slug}");
        $responseSlug->assertOk()
            ->assertJsonPath('data.id', $this->club->id)
            ->assertJsonPath('data.name', 'Austin Dinkers');

        // By ID
        $responseId = $this->getJson("/api/v1/public/clubs/{$this->club->id}");
        $responseId->assertOk()
            ->assertJsonPath('data.id', $this->club->id);
    });

    test('public tournament resolves by slug and numeric ID', function (): void {
        // By Slug
        $responseSlug = $this->getJson("/api/v1/public/tournaments/{$this->tournament->slug}");
        $responseSlug->assertOk()
            ->assertJsonPath('data.id', $this->tournament->id)
            ->assertJsonPath('data.name', 'Lone Star Pickleball Open');

        // By ID
        $responseId = $this->getJson("/api/v1/public/tournaments/{$this->tournament->id}");
        $responseId->assertOk()
            ->assertJsonPath('data.id', $this->tournament->id);
    });
});

describe('Owner Reports Database-Agnostic Audit', function (): void {
    test('owner reports endpoint succeeds without SQL function errors', function (): void {
        // Seed verified payment
        Payment::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->player->id,
            'amount' => 1500.00,
            'currency' => 'PHP',
            'payment_method' => 'bank_transfer',
            'transaction_reference' => 'PAY-TEST-12345',
            'status' => 'verified',
        ]);

        $token = $this->owner->createToken('owner_test_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'X-Tenant-ID' => $this->tenant->slug,
        ])->getJson('/api/v1/owners/reports');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'monthly_revenue',
                    'court_utilization',
                ],
            ]);
    });
});

describe('Tournament Match Cross-Tenant & Integrity Audit', function (): void {
    test('rejects submitting score for match belonging to another tournament', function (): void {
        $otherTournament = Tournament::create([
            'tenant_id' => $this->tenant->id,
            'organizer_id' => $this->owner->id,
            'name' => 'Other Tournament',
            'slug' => 'other-tournament',
            'format' => 'single_elimination',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeek()->addDays(2),
            'status' => 'upcoming',
        ]);

        $participant1 = TournamentParticipant::create([
            'tournament_id' => $otherTournament->id,
            'user_id' => $this->player->id,
            'status' => 'registered',
        ]);

        $matchOnOtherTournament = TournamentMatch::create([
            'tournament_id' => $otherTournament->id,
            'participant1_id' => $participant1->id,
            'status' => 'scheduled',
        ]);

        $organizer = User::create([
            'name' => 'Tournament Organizer',
            'email' => 'tourney-org@courtflex.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'organizer_status' => 'approved',
            'organizer_approved_at' => now(),
        ]);
        $this->tournament->update(['organizer_id' => $organizer->id]);

        $token = $organizer->createToken('organizer_token')->plainTextToken;

        // Attempt to submit score pointing to $this->tournament, but with match from $otherTournament
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson("/api/v1/organizers/tournaments/{$this->tournament->id}/matches/{$matchOnOtherTournament->id}/results", [
            'score' => '11-9, 11-8',
            'winner_id' => $participant1->id,
        ]);

        $response->assertStatus(404);
    });

    test('valid match score submission completes match successfully', function (): void {
        $participant1 = TournamentParticipant::create([
            'tournament_id' => $this->tournament->id,
            'user_id' => $this->player->id,
            'status' => 'registered',
        ]);

        $match = TournamentMatch::create([
            'tournament_id' => $this->tournament->id,
            'participant1_id' => $participant1->id,
            'status' => 'scheduled',
        ]);

        $organizer = User::create([
            'name' => 'Tournament Organizer',
            'email' => 'tourney-org@courtflex.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'organizer_status' => 'approved',
            'organizer_approved_at' => now(),
        ]);
        $this->tournament->update(['organizer_id' => $organizer->id]);

        $token = $organizer->createToken('organizer_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson("/api/v1/organizers/tournaments/{$this->tournament->id}/matches/{$match->id}/results", [
            'score' => '11-7, 11-5',
            'winner_id' => $participant1->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.score', '11-7, 11-5');

        expect($match->fresh()->status)->toBe('completed');
    });

    test('submitting a result advances the winner into the next bracket slot', function (): void {
        $participant1 = TournamentParticipant::create([
            'tournament_id' => $this->tournament->id,
            'user_id' => $this->player->id,
            'status' => 'registered',
        ]);
        $participant2 = TournamentParticipant::create([
            'tournament_id' => $this->tournament->id,
            'user_id' => $this->owner->id,
            'status' => 'registered',
        ]);

        $next = TournamentMatch::create([
            'tournament_id' => $this->tournament->id,
            'stage' => 'knockout',
            'round_number' => 2,
            'match_number' => 1,
            'status' => 'scheduled',
        ]);
        $match = TournamentMatch::create([
            'tournament_id' => $this->tournament->id,
            'stage' => 'knockout',
            'round_number' => 1,
            'match_number' => 1,
            'participant1_id' => $participant1->id,
            'participant2_id' => $participant2->id,
            'next_match_id' => $next->id,
            'next_side' => 0,
            'status' => 'scheduled',
        ]);

        $organizer = User::create([
            'name' => 'Tournament Organizer',
            'email' => 'tourney-org@courtflex.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'organizer_status' => 'approved',
            'organizer_approved_at' => now(),
        ]);
        $this->tournament->update(['organizer_id' => $organizer->id]);

        $token = $organizer->createToken('organizer_token')->plainTextToken;

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson("/api/v1/organizers/tournaments/{$this->tournament->id}/matches/{$match->id}/results", [
            'score' => '11-7, 11-5',
            'winner_id' => $participant1->id,
        ])->assertOk();

        expect($next->fresh()->participant1_id)->toBe($participant1->id);
    });

    test('starting with duplicate players leaves the tournament untouched', function (): void {
        $otherPlayer = User::create([
            'name' => 'Sam Second',
            'email' => 'sam@player.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
        ]);

        $this->tournament->update([
            'status' => 'registration',
            'match_type' => 'doubles',
            'registration_deadline' => now()->addDay(),
        ]);

        TournamentParticipant::create([
            'tournament_id' => $this->tournament->id,
            'user_id' => $this->player->id,
            'partner_id' => $this->owner->id,
            'status' => 'registered',
        ]);
        TournamentParticipant::create([
            'tournament_id' => $this->tournament->id,
            'user_id' => $otherPlayer->id,
            'partner_id' => $this->owner->id,
            'status' => 'registered',
        ]);

        $organizer = User::create([
            'name' => 'Tournament Organizer',
            'email' => 'tourney-org@courtflex.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'organizer_status' => 'approved',
            'organizer_approved_at' => now(),
        ]);
        $this->tournament->update(['organizer_id' => $organizer->id]);

        $token = $organizer->createToken('organizer_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson("/api/v1/tournaments/{$this->tournament->id}/start");

        $response->assertStatus(409);
        expect($response->json('message'))->toContain('only be on one team');
        expect($this->tournament->fresh()->status)->toBe('registration');
        expect(TournamentMatch::where('tournament_id', $this->tournament->id)->count())->toBe(0);
    });

    test('a valid start creates the full opening draw', function (): void {
        $this->tournament->update([
            'status' => 'registration',
            'match_type' => 'singles',
            'format' => 'single_elimination',
            'capacity' => 4,
            'registration_deadline' => now()->addDay(),
        ]);

        $players = collect([
            $this->player,
            $this->owner,
            User::create([
                'name' => 'Third Player',
                'email' => 'third@player.test',
                'password' => Hash::make('Password123!'),
                'account_status' => 'active',
            ]),
            User::create([
                'name' => 'Fourth Player',
                'email' => 'fourth@player.test',
                'password' => Hash::make('Password123!'),
                'account_status' => 'active',
            ]),
        ]);

        foreach ($players as $entryPlayer) {
            TournamentParticipant::create([
                'tournament_id' => $this->tournament->id,
                'user_id' => $entryPlayer->id,
                'status' => 'registered',
            ]);
        }

        $organizer = User::create([
            'name' => 'Tournament Organizer',
            'email' => 'tourney-org@courtflex.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'organizer_status' => 'approved',
            'organizer_approved_at' => now(),
        ]);
        $this->tournament->update(['organizer_id' => $organizer->id]);

        $token = $organizer->createToken('organizer_token')->plainTextToken;

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson("/api/v1/tournaments/{$this->tournament->id}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        expect($this->tournament->fresh()->status)->toBe('in_progress');
        expect(TournamentMatch::where('tournament_id', $this->tournament->id)->count())->toBe(3);
        expect(TournamentMatch::where('tournament_id', $this->tournament->id)
            ->where('round_number', 1)
            ->whereNotNull('match_id')
            ->count())->toBe(2);
    });

    test('organizers cannot register for their own tournament, but can edit and delete it', function (): void {
        $this->tournament->update([
            'status' => 'registration',
            'match_type' => 'singles',
            'capacity' => 8,
            'registration_deadline' => now()->addDay(),
        ]);
        $token = $this->owner->createToken('organizer_manage_token')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        $this->withHeaders($headers)
            ->postJson("/api/v1/tournaments/{$this->tournament->id}/register")
            ->assertStatus(403);

        $this->withHeaders($headers)
            ->patchJson("/api/v1/tournaments/{$this->tournament->id}", [
                'name' => 'Lone Star Open Revised',
                'description' => 'Moved to the evening.',
                'starts_at' => now()->addDays(8)->toIso8601String(),
                'registration_closes_at' => now()->addDays(6)->toIso8601String(),
                'capacity' => 16,
                'entry_fee' => '250.00',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Lone Star Open Revised')
            ->assertJsonPath('data.capacity', 16);

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/tournaments/{$this->tournament->id}")
            ->assertOk();

        expect(Tournament::query()->find($this->tournament->id))->toBeNull();
    });

    test('only the tournament organizer can edit or delete it', function (): void {
        $this->tournament->update([
            'status' => 'registration',
            'registration_deadline' => now()->addDay(),
        ]);
        $token = $this->player->createToken('player_manage_token')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        $this->withHeaders($headers)
            ->patchJson("/api/v1/tournaments/{$this->tournament->id}", [
                'name' => 'Not Mine',
            ])
            ->assertStatus(403);

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/tournaments/{$this->tournament->id}")
            ->assertStatus(403);

        expect(Tournament::query()->find($this->tournament->id))->not->toBeNull();
    });

    test('session organizers cannot join their own open play', function (): void {
        $session = OpenPlaySession::create([
            'tenant_id' => $this->tenant->id,
            'organizer_type' => 'venue',
            'organizer_id' => $this->tenant->id,
            'host_id' => $this->owner->id,
            'court_id' => $this->court->id,
            'title' => 'Friday Night Open Play',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'registration_deadline' => now()->addHours(12),
            'max_participants' => 16,
            'status' => 'published',
        ]);
        $token = $this->owner->createToken('host_join_token')->plainTextToken;

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/open-play/{$session->id}/join")
            ->assertStatus(403)
            ->assertJsonPath('message', 'Only players can join open play sessions.');
    });

    test('a finished knockout returns the champion and all three runner-up places', function (): void {
        $this->tournament->update([
            'status' => 'completed',
            'match_type' => 'singles',
            'format' => 'single_elimination',
            'capacity' => 4,
        ]);

        $players = collect([$this->player, $this->owner]);
        foreach (['Third Player', 'Fourth Player'] as $index => $name) {
            $players->push(User::create([
                'name' => $name,
                'email' => 'podium'.($index + 3).'@player.test',
                'password' => Hash::make('Password123!'),
                'account_status' => 'active',
            ]));
        }

        $entries = $players->values()->map(fn (User $player, int $index): TournamentParticipant => TournamentParticipant::create([
            'tournament_id' => $this->tournament->id,
            'user_id' => $player->id,
            'seed' => $index + 1,
            'status' => 'registered',
        ]));

        $this->tournament->update(['champion_participant_id' => $entries[0]->id]);

        foreach ([
            [1, 1, $entries[0]->id, $entries[1]->id, $entries[0]->id],
            [1, 2, $entries[2]->id, $entries[3]->id, $entries[2]->id],
            [2, 1, $entries[0]->id, $entries[2]->id, $entries[0]->id],
        ] as [$round, $slot, $firstId, $secondId, $winnerId]) {
            TournamentMatch::create([
                'tournament_id' => $this->tournament->id,
                'round_number' => $round,
                'match_number' => $slot,
                'stage' => 'knockout',
                'participant1_id' => $firstId,
                'participant2_id' => $secondId,
                'winner_id' => $winnerId,
                'status' => 'completed',
            ]);
        }

        $detail = CompetitionView::detail($this->tournament->fresh(), $this->owner->id);

        expect(array_column($detail['podium'], 'label'))->toBe([
            'Champion',
            '1st runner-up',
            '2nd runner-up',
            '3rd runner-up',
        ])->and(array_column($detail['podium'], 'entry'))->toHaveCount(4)
            ->and($detail['podium'][1]['entry']['id'])->toBe((string) $entries[2]->id)
            ->and($detail['podium'][2]['entry']['id'])->toBe((string) $entries[1]->id)
            ->and($detail['podium'][3]['entry']['id'])->toBe((string) $entries[3]->id);
    });
});

describe('Player Clubs Resiliency Audit', function (): void {
    test('player clubs endpoint handles list and membership mappings cleanly', function (): void {
        $token = $this->player->createToken('player_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->getJson('/api/v1/players/clubs');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Austin Dinkers')
            ->assertJsonPath('data.0.role', 'member');
    });
});
