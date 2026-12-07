<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Compat\MePayload;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->artisan('sysadmin:create', [
        '--name' => 'Ops Sysadmin',
        '--email' => 'sysadmin@courtflex.test',
        '--password' => 'Password123!',
        '--no-interaction' => true,
    ])->assertSuccessful();

    $this->sysadmin = User::query()->where('email', 'sysadmin@courtflex.test')->firstOrFail();
    $this->superAdmin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();
    $this->player = User::factory()->create(['account_status' => 'active']);
});

describe('System Operations Administrator (sysadmin) Portal', function (): void {
    test('strict role separation between sysadmin, super_admin, and player', function (): void {
        // sysadmin can access /api/v1/sysadmin/* but is forbidden from /api/v1/admin/*
        $this->actingAs($this->sysadmin)->getJson('/api/v1/sysadmin/dashboard')->assertOk();
        $this->actingAs($this->sysadmin)->getJson('/api/v1/sysadmin/health')->assertOk();
        $this->actingAs($this->sysadmin)->getJson('/api/v1/sysadmin/database-backups')->assertOk();
        $this->actingAs($this->sysadmin)->getJson('/api/v1/admin/users')->assertForbidden();
        $this->actingAs($this->sysadmin)->getJson('/api/v1/admin/dashboard')->assertForbidden();

        // super_admin keeps /api/v1/admin/* but is forbidden from /api/v1/sysadmin/*
        $this->actingAs($this->superAdmin)->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->actingAs($this->superAdmin)->getJson('/api/v1/sysadmin/health')->assertForbidden();

        // regular player is forbidden from both
        $this->actingAs($this->player)->getJson('/api/v1/sysadmin/health')->assertForbidden();
        $this->actingAs($this->player)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    });

    test('MePayload separates sysadmin from super_admin global_roles and disables player onboarding', function (): void {
        $sysadminMe = MePayload::for($this->sysadmin);
        $superAdminMe = MePayload::for($this->superAdmin);

        expect($sysadminMe['global_roles'])->toBe(['sysadmin'])
            ->and($sysadminMe['needs_onboarding'])->toBeFalse()
            ->and($superAdminMe['global_roles'])->toBe(['admin']);
    });

    test('sysadmin health and logs endpoints return structured observability data', function (): void {
        AuditLog::create([
            'action' => 'sysadmin.test',
            'entity_type' => 'system',
            'entity_id' => 1,
        ]);

        $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/health')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'overall_status',
                    'checked_at',
                    'checks' => ['database', 'cache', 'disk', 'queues', 'scheduler', 'backups', 'mail'],
                    'runtime' => ['php_version', 'laravel_version', 'app_env', 'app_debug'],
                ],
            ]);

        $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/logs/audit')
            ->assertOk()
            ->assertJsonPath('data.retention_days', 90);

        $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/logs/email')
            ->assertOk();

        $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/logs/backups')
            ->assertOk();

        $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/logs/application')
            ->assertOk();
    });

    test('sysadmin config inspector masks secrets and exports sanitized .env.docker template', function (): void {
        $fakeAppKey = 'base64:'.base64_encode(str_repeat('S', 32));
        config([
            'app.key' => $fakeAppKey,
            'database.redis.default.password' => 'ULTRA_SECRET_REDIS_PASS',
        ]);

        $configResponse = $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/config')
            ->assertOk()
            ->assertJsonStructure(['data' => ['runtime', 'editable_overrides', 'readiness_checks']]);

        expect($configResponse->getContent())
            ->not->toContain($fakeAppKey)
            ->not->toContain('ULTRA_SECRET_REDIS_PASS');

        $templateResponse = $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/config/env-docker-template')
            ->assertOk()
            ->assertJsonPath('data.filename', '.env');

        expect((string) $templateResponse->json('data.content'))
            ->toContain('APP_KEY=base64:REPLACE_WITH_APP_KEY')
            ->not->toContain($fakeAppKey)
            ->not->toContain('ULTRA_SECRET_REDIS_PASS');

        $updateResponse = $this->actingAs($this->sysadmin)
            ->patchJson('/api/v1/sysadmin/config', [
                'app_name' => 'CourtFlex Ops',
                'audit_log_retention_days' => 120,
                'backup_weekly_report_enabled' => true,
                'mailtrap_password' => 'SUPER_SECRET_SMTP_PASS_999',
                'telegram_backup_bot_token' => '123456:TELEGRAM_SECRET_TOKEN',
            ])
            ->assertOk()
            ->assertJsonPath('data.editable_overrides.audit_log_retention_days', 120)
            ->assertJsonPath('data.editable_overrides.app_name', 'CourtFlex Ops')
            ->assertJsonPath('data.secrets.mailtrap_password_set', true)
            ->assertJsonPath('data.secrets.telegram_backup_bot_token_set', true);

        // Secrets must never appear in API responses or audit_logs
        expect($updateResponse->getContent())
            ->not->toContain('SUPER_SECRET_SMTP_PASS_999')
            ->not->toContain('123456:TELEGRAM_SECRET_TOKEN')
            ->and(config('audit.retention_days'))->toBe(120)
            ->and(config('mail.mailers.mailtrap.password'))->toBe('SUPER_SECRET_SMTP_PASS_999');

        $auditEntry = AuditLog::query()->where('action', 'sysadmin.config.updated')->latest('id')->firstOrFail();
        expect(json_encode($auditEntry->new_values))
            ->not->toContain('SUPER_SECRET_SMTP_PASS_999')
            ->not->toContain('123456:TELEGRAM_SECRET_TOKEN')
            ->toContain('[REDACTED]');

        // Test email endpoint works
        Mail::fake();
        $this->actingAs($this->sysadmin)
            ->postJson('/api/v1/sysadmin/config/test-email', ['recipient' => 'ops@courtflex.test'])
            ->assertOk()
            ->assertJsonPath('data.recipient', 'ops@courtflex.test');

        // Reset overrides clears stored DB settings
        $this->actingAs($this->sysadmin)
            ->postJson('/api/v1/sysadmin/config/reset', ['section' => 'mail'])
            ->assertOk()
            ->assertJsonPath('data.section', 'mail');
    });

    test('sysadmin can toggle google_auth_enabled true and false at runtime', function (): void {
        config([
            'services.google.enabled' => false,
            'services.google.client_id' => 'test-google-client-id.apps.googleusercontent.com',
        ]);

        // Enable Google Auth via sysadmin config endpoint
        $this->actingAs($this->sysadmin)
            ->patchJson('/api/v1/sysadmin/config', [
                'google_auth_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.editable_overrides.google_auth_enabled', true)
            ->assertJsonPath('data.runtime.google_auth.enabled', true);

        expect((bool) config('services.google.enabled'))->toBeTrue();

        $this->getJson('/api/v1/public/app-config')
            ->assertOk()
            ->assertJsonPath('data.google_auth_enabled', true);

        $enabledTemplate = $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/config/env-docker-template')
            ->assertOk();
        expect((string) $enabledTemplate->json('data.content'))->toContain('GOOGLE_AUTH=true');

        // Disable Google Auth via sysadmin config endpoint
        $this->actingAs($this->sysadmin)
            ->patchJson('/api/v1/sysadmin/config', [
                'google_auth_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.editable_overrides.google_auth_enabled', false)
            ->assertJsonPath('data.runtime.google_auth.enabled', false);

        expect((bool) config('services.google.enabled'))->toBeFalse();

        $this->getJson('/api/v1/public/app-config')
            ->assertOk()
            ->assertJsonPath('data.google_auth_enabled', false);

        $disabledTemplate = $this->actingAs($this->sysadmin)
            ->getJson('/api/v1/sysadmin/config/env-docker-template')
            ->assertOk();
        expect((string) $disabledTemplate->json('data.content'))->toContain('GOOGLE_AUTH=false');
    });

    test('sysadmin operations actions execute and record audit logs', function (): void {
        Notification::fake();
        config(['database-backup.notifications.email' => 'ops@courtflex.test']);

        $this->actingAs($this->sysadmin)
            ->postJson('/api/v1/sysadmin/ops/cache-clear')
            ->assertOk();

        $this->actingAs($this->sysadmin)
            ->postJson('/api/v1/sysadmin/ops/audit-logs/prune', ['pretend' => true])
            ->assertOk()
            ->assertJsonPath('data.pretend', true);

        $this->actingAs($this->sysadmin)
            ->postJson('/api/v1/sysadmin/ops/backups/weekly-report')
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'sysadmin.ops.cache_cleared']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sysadmin.ops.weekly_backup_report_sent']);
    });
});
