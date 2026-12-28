<?php

use App\Models\SyncOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a device cannot send a change far larger than a real one', function (): void {
    config(['sync.max_operation_bytes' => 2048]);
    $user = User::factory()->create(['account_status' => 'active']);

    $this->actingAs($user)->postJson('/api/v1/sync/push', [
        'device_id' => 'phone',
        'operations' => [[
            'id' => 'op-1', 'idempotency_key' => 'big-1', 'entity_type' => 'desk', 'entity_id' => '1', 'operation' => 'UPDATE',
            'payload' => ['kind' => 'walk_in', 'body' => ['notes' => str_repeat('x', 4000)]],
        ]],
    ])->assertUnprocessable()->assertJsonValidationErrors('operations.0.payload');

    expect(SyncOperation::query()->count())->toBe(0);
});
