<?php

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Sysadmin\SystemConfigService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->platform = Tenant::create([
        'name' => 'CourtFlex Platform',
        'slug' => 'platform',
        'business_email' => 'platform@courtflex.test',
        'status' => 'active',
    ]);

    $this->sysadmin = User::create([
        'name' => 'Sysadmin Ops',
        'email' => 'sysadmin@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    TenantUser::create([
        'tenant_id' => $this->platform->id,
        'user_id' => $this->sysadmin->id,
        'role_id' => Role::where('name', 'sysadmin')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->player = User::create([
        'name' => 'Regular Player',
        'email' => 'player@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);
});

it('allows only sysadmin to manage offline sync and brackets runtime settings', function (): void {
    // Non-sysadmin is blocked
    $this->actingAs($this->player, 'sanctum')
        ->patchJson('/api/v1/sysadmin/config', ['sync_enabled' => true])
        ->assertStatus(403);

    // Sysadmin updates all 7 Offline Sync & Brackets settings
    $update = $this->actingAs($this->sysadmin, 'sanctum')
        ->patchJson('/api/v1/sysadmin/config', [
            'sync_enabled' => true,
            'sync_tracking_enabled' => true,
            'sync_min_client_version' => '1.2.0',
            'sync_max_push_batch' => 75,
            'sync_pull_limit' => 120,
            'sync_max_pull_limit' => 300,
            'brackets_enabled' => true,
        ]);

    $update->assertOk()
        ->assertJsonPath('data.editable_overrides.sync_enabled', true)
        ->assertJsonPath('data.editable_overrides.sync_tracking_enabled', true)
        ->assertJsonPath('data.editable_overrides.sync_min_client_version', '1.2.0')
        ->assertJsonPath('data.editable_overrides.sync_max_push_batch', 75)
        ->assertJsonPath('data.editable_overrides.sync_pull_limit', 120)
        ->assertJsonPath('data.editable_overrides.sync_max_pull_limit', 300)
        ->assertJsonPath('data.editable_overrides.brackets_enabled', true);

    expect(config('sync.enabled'))->toBeTrue();
    expect(config('sync.tracking_enabled'))->toBeTrue();
    expect(config('sync.min_client_version'))->toBe('1.2.0');
    expect(config('sync.max_push_batch_size'))->toBe(75);
    expect(config('sync.default_pull_limit'))->toBe(120);
    expect(config('sync.max_pull_limit'))->toBe(300);
    expect(config('brackets.enabled'))->toBeTrue();

    // Env export includes all 7 variables
    $envExport = app(SystemConfigService::class)->exportSanitizedEnvDocker();
    expect($envExport)->toContain('COURTFLEX_SYNC_ENABLED=true');
    expect($envExport)->toContain('COURTFLEX_SYNC_TRACKING_ENABLED=true');
    expect($envExport)->toContain('COURTFLEX_SYNC_MIN_CLIENT_VERSION=1.2.0');
    expect($envExport)->toContain('COURTFLEX_SYNC_MAX_PUSH_BATCH=75');
    expect($envExport)->toContain('COURTFLEX_SYNC_PULL_LIMIT=120');
    expect($envExport)->toContain('COURTFLEX_SYNC_MAX_PULL_LIMIT=300');
    expect($envExport)->toContain('COURTFLEX_BRACKETS_ENABLED=true');

    // Sysadmin can reset the sync_brackets section cleanly
    $this->actingAs($this->sysadmin, 'sanctum')
        ->postJson('/api/v1/sysadmin/config/reset', ['section' => 'sync_brackets'])
        ->assertOk()
        ->assertJsonPath('data.removed_overrides', 7);
});
