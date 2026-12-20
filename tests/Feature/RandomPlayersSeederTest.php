<?php

use App\Models\PlayerProfile;
use App\Models\User;
use Database\Seeders\RandomPlayersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('RandomPlayersSeeder creates 12 players and can run again safely', function (): void {
    $this->seed(RandomPlayersSeeder::class);
    $this->seed(RandomPlayersSeeder::class);

    expect(User::query()->where('email', 'like', 'openplay.player%@demo.courtflex.test')->count())->toBe(12)
        ->and(PlayerProfile::query()->count())->toBe(12);
});
