<?php

namespace Database\Factories;

use App\Models\OfflineEventHold;
use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OfflineEventHold>
 */
class OfflineEventHoldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_type' => OfflineEventHold::EVENT_OPEN_PLAY,
            'event_id' => OpenPlaySession::factory(),
            'user_id' => User::factory(),
            'device_id' => 'device-'.fake()->unique()->numerify('####'),
            'device_label' => 'Chrome on Android',
            'expires_at' => now()->addDay(),
            'active_key' => fn (array $attributes): string => OfflineEventHold::activeKey($attributes['event_type'], (int) $attributes['event_id']),
        ];
    }
}
