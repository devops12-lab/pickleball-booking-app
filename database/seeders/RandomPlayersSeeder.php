<?php

namespace Database\Seeders;

use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seed 12 random player accounts for Open Play testing.
 *
 * Safe to run more than once: each player is matched by a fixed email.
 * Password for every seeded player is DemoUsersSeeder::DEMO_PASSWORD.
 */
class RandomPlayersSeeder extends Seeder
{
    public function run(): void
    {
        $skillLevels = ['beginner', 'intermediate', 'advanced'];

        for ($i = 1; $i <= 12; $i++) {
            $name = fake()->name();
            $gender = fake()->randomElement(['male', 'female']);
            $email = sprintf('openplay.player%02d@demo.courtflex.test', $i);

            $user = User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'gender' => $gender,
                    'phone' => '+63 917 100 '.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                    'password' => Hash::make(DemoUsersSeeder::DEMO_PASSWORD),
                    'account_status' => 'active',
                    'email_verified_at' => now(),
                ],
            );

            PlayerProfile::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'display_name' => $user->name,
                    'skill_level' => fake()->randomElement($skillLevels),
                    'play_formats' => ['singles', 'doubles'],
                    'preferred_times' => ['morning', 'evening'],
                    'visibility' => 'public',
                    // The default avatar always follows the gender.
                    'avatar_style' => $gender,
                    'onboarded_at' => now(),
                ],
            );

            PlayerStatistic::firstOrCreate(
                ['user_id' => $user->id],
                ['current_rating' => fake()->randomFloat(2, 1000, 1800)],
            );
        }
    }
}
