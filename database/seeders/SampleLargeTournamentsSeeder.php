<?php

namespace Database\Seeders;

use App\Models\Court;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Services\Sync\SyncChangeTracker;
use App\Support\Compat\CompetitionView;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Seeds two sample 100-player tournaments (1 Singles with 100 entries,
 * 1 Doubles with 50 pairs / 100 players) without touching existing records.
 *
 * Safe to run multiple times (idempotent by player email and tournament slug).
 */
class SampleLargeTournamentsSeeder extends Seeder
{
    public function run(): void
    {
        SyncChangeTracker::withoutAutoTracking(function (): void {
            DB::transaction(function (): void {
                $venue = Tenant::query()
                    ->where('status', 'active')
                    ->whereHas('courts')
                    ->first()
                    ?? Tenant::query()->first();

                if ($venue === null) {
                    $this->command?->error('No active venue/tenant found. Seed base venues first.');

                    return;
                }

                $organizerRole = Role::query()->where('name', 'organizer')->first();
                $organizer = User::query()->firstOrCreate(
                    ['email' => 'tourney.organizer@demo.courtflex.test'],
                    [
                        'name' => 'Tournament Organizer',
                        'phone' => '+63 918 200 0000',
                        'password' => Hash::make(DemoUsersSeeder::DEMO_PASSWORD),
                        'account_status' => 'active',
                        'email_verified_at' => now(),
                        'organizer_status' => 'approved',
                        'organizer_approved_at' => now(),
                    ],
                );

                if ($organizerRole !== null) {
                    TenantUser::query()->updateOrCreate(
                        ['tenant_id' => $venue->id, 'user_id' => $organizer->id],
                        ['role_id' => $organizerRole->id, 'staff_role' => null, 'status' => 'active'],
                    );
                }

                $courtIds = Court::query()
                    ->where('tenant_id', $venue->id)
                    ->where('is_active', true)
                    ->pluck('id')
                    ->map(static fn (mixed $id): string => (string) $id)
                    ->values()
                    ->all();

                $passwordHash = Hash::make(DemoUsersSeeder::DEMO_PASSWORD);
                $skillLevels = ['beginner', 'novice', 'intermediate', 'advanced', 'pro'];

                /** @var list<array{user: User, rating: int}> $players */
                $players = [];

                for ($i = 1; $i <= 100; $i++) {
                    $email = sprintf('tourney.player%03d@demo.courtflex.test', $i);
                    $name = fake()->name();
                    $gender = $i % 2 === 0 ? 'female' : 'male';

                    $user = User::query()->firstOrCreate(
                        ['email' => $email],
                        [
                            'name' => $name,
                            'gender' => $gender,
                            'phone' => '+63 918 200 '.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                            'password' => $passwordHash,
                            'account_status' => 'active',
                            'email_verified_at' => now(),
                        ],
                    );

                    PlayerProfile::query()->firstOrCreate(
                        ['user_id' => $user->id],
                        [
                            'display_name' => $user->name,
                            'skill_level' => $skillLevels[($i - 1) % count($skillLevels)],
                            'play_formats' => ['singles', 'doubles'],
                            'preferred_times' => ['morning', 'evening'],
                            'visibility' => 'public',
                            // The default avatar always follows the gender.
                            'avatar_style' => $gender,
                            'onboarded_at' => now(),
                        ],
                    );

                    $rating = 1100 + (($i * 37) % 1000);

                    PlayerStatistic::query()->firstOrCreate(
                        ['user_id' => $user->id],
                        [
                            'current_rating' => $rating,
                            'singles_rating' => $rating,
                            'doubles_rating' => $rating + 25,
                        ],
                    );

                    $players[] = ['user' => $user, 'rating' => $rating];
                }

                // Order highest rating first for realistic tournament seeding
                usort($players, static fn (array $a, array $b): int => $b['rating'] <=> $a['rating']);

                $startsAt = now()->addDays(7)->setTime(8, 0);
                $game = CompetitionView::game([
                    'points_to_win' => 11,
                    'win_by' => 2,
                    'best_of' => 3,
                ]);

                // ── 1. Singles Tournament (100 players / 100 entries) ───────────────
                $singles = Tournament::query()->updateOrCreate(
                    ['slug' => 'courtflex-grand-singles-open-100'],
                    [
                        'tenant_id' => $venue->id,
                        'venue_id' => $venue->id,
                        'organizer_id' => $organizer->id,
                        'host_type' => 'venue',
                        'host_id' => $venue->id,
                        'name' => 'CourtFlex Grand Singles Open (100 Players)',
                        'description' => 'Sample 100-player singles championship tournament with rated seeding.',
                        'format' => 'single_elimination',
                        'match_type' => 'singles',
                        'court_ids' => $courtIds,
                        'game' => $game,
                        'starts_at' => $startsAt,
                        'ends_at' => $startsAt->copy()->addHours(10),
                        'registration_deadline' => $startsAt->copy()->subDay(),
                        'entry_fee' => 250.00,
                        'max_teams' => 100,
                        'capacity' => 100,
                        'pools' => null,
                        'status' => 'registration',
                        'visibility' => 'public',
                        'seeding_mode' => 'rating',
                    ],
                );

                $singlesCategory = TournamentCategory::query()->firstOrCreate(
                    ['tournament_id' => $singles->id, 'name' => 'Open Singles'],
                    ['division' => 'open', 'skill_level' => 'all'],
                );

                foreach ($players as $idx => $entry) {
                    TournamentParticipant::query()->updateOrCreate(
                        [
                            'tournament_id' => $singles->id,
                            'user_id' => $entry['user']->id,
                        ],
                        [
                            'tournament_category_id' => $singlesCategory->id,
                            'partner_id' => null,
                            'team_name' => null,
                            'seed' => $idx + 1,
                            'rating' => $entry['rating'],
                            'status' => 'registered',
                            'payment_status' => 'paid',
                        ],
                    );
                }

                // ── 2. Doubles Tournament (100 players / 50 pairs) ──────────────────
                $doubles = Tournament::query()->updateOrCreate(
                    ['slug' => 'courtflex-grand-doubles-classic-100'],
                    [
                        'tenant_id' => $venue->id,
                        'venue_id' => $venue->id,
                        'organizer_id' => $organizer->id,
                        'host_type' => 'venue',
                        'host_id' => $venue->id,
                        'name' => 'CourtFlex Grand Doubles Classic (100 Players)',
                        'description' => 'Sample 100-player (50 pairs) doubles championship tournament with rated seeding.',
                        'format' => 'single_elimination',
                        'match_type' => 'doubles',
                        'court_ids' => $courtIds,
                        'game' => $game,
                        'starts_at' => $startsAt->copy()->addDay(),
                        'ends_at' => $startsAt->copy()->addDay()->addHours(10),
                        'registration_deadline' => $startsAt->copy(),
                        'entry_fee' => 400.00,
                        'max_teams' => 50,
                        'capacity' => 50,
                        'pools' => null,
                        'status' => 'registration',
                        'visibility' => 'public',
                        'seeding_mode' => 'rating',
                    ],
                );

                $doublesCategory = TournamentCategory::query()->firstOrCreate(
                    ['tournament_id' => $doubles->id, 'name' => 'Open Doubles'],
                    ['division' => 'open', 'skill_level' => 'all'],
                );

                for ($pair = 0; $pair < 50; $pair++) {
                    $p1 = $players[$pair * 2];
                    $p2 = $players[$pair * 2 + 1];
                    $avgRating = (int) round(($p1['rating'] + $p2['rating']) / 2);

                    $last1 = trim((string) strrchr(' '.$p1['user']->name, ' '));
                    $last2 = trim((string) strrchr(' '.$p2['user']->name, ' '));

                    TournamentParticipant::query()->updateOrCreate(
                        [
                            'tournament_id' => $doubles->id,
                            'user_id' => $p1['user']->id,
                        ],
                        [
                            'tournament_category_id' => $doublesCategory->id,
                            'partner_id' => $p2['user']->id,
                            'team_name' => "{$last1} / {$last2}",
                            'seed' => $pair + 1,
                            'rating' => $avgRating,
                            'status' => 'registered',
                            'payment_status' => 'paid',
                        ],
                    );
                }

                $this->command?->info("Seeded Singles tournament #{$singles->id} ({$singles->slug}) with 100 players and Doubles tournament #{$doubles->id} ({$doubles->slug}) with 50 pairs (100 players).");
            });
        });
    }
}
