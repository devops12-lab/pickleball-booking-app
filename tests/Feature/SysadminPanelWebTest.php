<?php

use App\Models\User;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->artisan('sysadmin:create', [
        '--name' => 'Panel Sysadmin',
        '--email' => 'panel.sysadmin@courtflex.test',
        '--password' => 'Password123!',
        '--no-interaction' => true,
    ])->assertSuccessful();

    $this->sysadmin = User::query()->where('email', 'panel.sysadmin@courtflex.test')->firstOrFail();
    $this->superAdmin = User::query()->where('email', 'admin@courtflex.test')->firstOrFail();
    $this->player = User::factory()->create(['account_status' => 'active']);
});

describe('SysAdmin Web Panel (/sysadmin/panel)', function (): void {
    test('unauthenticated requests to /sysadmin/panel redirect to /sysadmin/login', function (): void {
        $this->get('/sysadmin/panel')
            ->assertRedirect(route('sysadmin.panel.login'));
    });

    test('login page renders with no-store cache headers', function (): void {
        $response = $this->get('/sysadmin/login');

        $response->assertOk()
            ->assertSee('System Operations')
            ->assertHeader('Pragma', 'no-cache');

        expect(strtolower((string) $response->headers->get('Cache-Control')))->toContain('no-store');
    });

    test('non-sysadmin accounts cannot sign in or access /sysadmin/panel', function (): void {
        $this->post('/sysadmin/login', [
            'email' => 'admin@courtflex.test',
            'password' => 'Password123!',
        ])->assertSessionHasErrors('email');

        $this->assertGuest('sysadmin');

        $this->actingAs($this->superAdmin, 'sysadmin')
            ->get('/sysadmin/panel')
            ->assertRedirect(route('sysadmin.panel.login'))
            ->assertSessionHasErrors('email');

        $this->actingAs($this->player, 'sysadmin')
            ->get('/sysadmin/panel')
            ->assertRedirect(route('sysadmin.panel.login'));

        // Login page renders for non-sysadmin sessions (no redirect loop).
        $this->actingAs($this->player, 'sysadmin')
            ->get('/sysadmin/login')
            ->assertOk();

        // JSON panel API keeps returning a JSON 403 for the panel script.
        $this->actingAs($this->player, 'sysadmin')
            ->getJson('/sysadmin/panel/api/health')
            ->assertForbidden();
    });

    test('being signed in to the main app does not open the panel', function (): void {
        $this->actingAs($this->sysadmin, 'web')
            ->get('/sysadmin/panel')
            ->assertRedirect(route('sysadmin.panel.login'));

        $this->getJson('/sysadmin/panel/api/health')->assertUnauthorized();
    });

    test('unauthenticated /sysadmin root and panel API respond appropriately', function (): void {
        $this->get('/sysadmin')->assertRedirect('/sysadmin/panel');

        $this->getJson('/sysadmin/panel/api/health')->assertUnauthorized();
    });

    test('sysadmin can sign in, view /sysadmin/panel, and sign out', function (): void {
        $this->post('/sysadmin/login', [
            'email' => 'panel.sysadmin@courtflex.test',
            'password' => 'Password123!',
        ])->assertRedirect(route('sysadmin.panel'));

        $this->assertAuthenticatedAs($this->sysadmin, 'sysadmin');

        $panel = $this->get('/sysadmin/panel');
        $panel->assertOk()
            ->assertSee('System Health')
            ->assertSee('Database Backups')
            ->assertSee('Centralized Logs')
            ->assertSee('name="google_auth_enabled"', false)
            ->assertSee('Enable Google Auth (GOOGLE_AUTH)')
            ->assertSee('panel.sysadmin@courtflex.test');

        expect(strtolower((string) $panel->headers->get('Cache-Control')))->toContain('no-store');

        $this->post('/sysadmin/logout')
            ->assertRedirect(route('sysadmin.panel.login'));

        $this->assertGuest('sysadmin');
    });

    test('same-origin /sysadmin/panel/api endpoints work over web session on any host (e.g. Herd .test) and use .env locally', function (): void {
        $this->actingAs($this->sysadmin, 'sysadmin');

        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/health')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/logs/audit')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/logs/email')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/logs/backups')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/logs/application')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/database-backups?per_page=25')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/backup-schedules')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/ops/failed-jobs')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/config')->assertOk();
        $this->getJson('http://pickleball-booking-app.test/sysadmin/panel/api/config/env-docker-template')
            ->assertOk()
            ->assertJsonPath('data.filename', '.env');

        $this->patchJson('http://pickleball-booking-app.test/sysadmin/panel/api/config', [
            'google_auth_enabled' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.editable_overrides.google_auth_enabled', true);

        $this->patchJson('http://pickleball-booking-app.test/sysadmin/panel/api/config', [
            'google_auth_enabled' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.editable_overrides.google_auth_enabled', false);
    });
});
