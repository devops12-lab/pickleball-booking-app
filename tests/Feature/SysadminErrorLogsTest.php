<?php

use App\Models\ErrorLog;
use App\Models\User;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
});

describe('backend error capture', function (): void {
    test('reported exceptions are captured with a copyable public id', function (): void {
        report(new RuntimeException('Payment gateway timeout'));

        $log = ErrorLog::query()->sole();

        expect($log->source)->toBe('backend')
            ->and($log->level)->toBe('error')
            ->and($log->message)->toBe('Payment gateway timeout')
            ->and($log->exception_class)->toBe(RuntimeException::class)
            ->and($log->public_id)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
            ->and($log->fingerprint)->toHaveLength(64)
            ->and($log->occurred_at)->not->toBeNull();
    });

    test('error-level log writes are captured', function (): void {
        Log::error('Cache node unreachable', ['node' => 'redis-2']);

        $log = ErrorLog::query()->sole();

        expect($log->source)->toBe('backend')
            ->and($log->level)->toBe('error')
            ->and($log->message)->toBe('Cache node unreachable')
            ->and($log->context)->toBe(['node' => 'redis-2']);
    });

    test('client-noise exceptions (404, validation, auth) are not captured', function (): void {
        report(new ModelNotFoundException);
        report(new NotFoundHttpException);
        report(new ValidationException(app('validator')->make([], [])));

        expect(ErrorLog::query()->count())->toBe(0);
    });

    test('secrets are redacted before storage', function (): void {
        Log::error('Login failed for password=hunter2 token=sk-live-abcdef123456789');

        $log = ErrorLog::query()->sole();

        expect($log->message)->not->toContain('hunter2')
            ->and($log->message)->toContain('[REDACTED]')
            ->and($log->message)->not->toContain('sk-live-abcdef123456789');
    });
});

describe('frontend error ingestion (POST /api/v1/errors)', function (): void {
    test('accepts a frontend error report and stores it with source frontend', function (): void {
        $response = $this->postJson('/api/v1/errors', [
            'message' => 'Uncaught TypeError: Cannot read properties of undefined',
            'level' => 'error',
            'exception_class' => 'TypeError',
            'file' => 'assets/bookings-abc123.js',
            'line' => 412,
            'stack' => 'TypeError: Cannot read properties of undefined\n    at confirmBooking (bookings.js:412:19)',
            'url' => 'https://courtflex.online/home',
            'context' => ['screen' => 'home', 'api_key' => 'should-be-redacted'],
        ]);

        $response->assertCreated()->assertJsonPath('success', true);

        $log = ErrorLog::query()->sole();

        expect($log->source)->toBe('frontend')
            ->and($log->level)->toBe('error')
            ->and($log->exception_class)->toBe('TypeError')
            ->and($log->line)->toBe(412)
            ->and($log->ip_address)->not->toBeNull()
            ->and($log->context['screen'])->toBe('home')
            ->and($log->context['api_key'])->toBe('[REDACTED]');
    });

    test('rejects reports without a message', function (): void {
        $this->postJson('/api/v1/errors', ['level' => 'error'])
            ->assertStatus(422);
    });

    test('unknown levels are normalized to error', function (): void {
        $this->postJson('/api/v1/errors', ['message' => 'boom', 'level' => 'catastrophic'])
            ->assertCreated();

        expect(ErrorLog::query()->sole()->level)->toBe('error');
    });

    test('ingestion is rate limited per IP', function (): void {
        foreach (range(1, 20) as $attempt) {
            $this->postJson('/api/v1/errors', ['message' => "boom #{$attempt}"])
                ->assertCreated();
        }

        $this->postJson('/api/v1/errors', ['message' => 'one too many'])
            ->assertStatus(429);
    });
});

describe('sysadmin error log management', function (): void {
    beforeEach(function (): void {
        ErrorLog::create([
            'public_id' => '01JZZZZZZZZZZZZZZZZZZZBACK',
            'source' => 'backend',
            'level' => 'critical',
            'message' => 'Database connection lost',
            'exception_class' => PDOException::class,
            'file' => '/app/Services/DatabaseBackupService.php',
            'line' => 88,
            'stack_trace' => '#0 /app/Services/DatabaseBackupService.php(88): PDO->query()',
            'fingerprint' => hash('sha256', 'backend-lost'),
            'occurred_at' => now()->subHour(),
        ]);

        ErrorLog::create([
            'public_id' => '01JZZZZZZZZZZZZZZZZZZZFRNT',
            'source' => 'frontend',
            'level' => 'error',
            'message' => 'Uncaught TypeError in booking form',
            'file' => 'assets/bookings.js',
            'line' => 12,
            'stack_trace' => 'TypeError: x is undefined',
            'fingerprint' => hash('sha256', 'frontend-typeerror'),
            'occurred_at' => now(),
        ]);

        $this->actingAs($this->sysadmin, 'sysadmin');
    });

    test('panel lists error logs with stats', function (): void {
        $this->getJson('/sysadmin/panel/api/error-logs')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.stats.total', 2)
            ->assertJsonPath('data.stats.backend.total', 1)
            ->assertJsonPath('data.stats.frontend.total', 1);
    });

    test('panel filters by source, level, and search term', function (): void {
        $this->getJson('/sysadmin/panel/api/error-logs?source=frontend')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.public_id', '01JZZZZZZZZZZZZZZZZZZZFRNT');

        $this->getJson('/sysadmin/panel/api/error-logs?level=critical')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.public_id', '01JZZZZZZZZZZZZZZZZZZZBACK');

        $this->getJson('/sysadmin/panel/api/error-logs?search=booking form')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);
    });

    test('panel shows full detail including stack trace', function (): void {
        $log = ErrorLog::query()->where('source', 'backend')->firstOrFail();

        $this->getJson("/sysadmin/panel/api/error-logs/{$log->id}")
            ->assertOk()
            ->assertJsonPath('data.public_id', '01JZZZZZZZZZZZZZZZZZZZBACK')
            ->assertJsonPath('data.stack_trace', $log->stack_trace);
    });

    test('panel can delete a single error entry', function (): void {
        $log = ErrorLog::query()->where('source', 'frontend')->firstOrFail();

        $this->deleteJson("/sysadmin/panel/api/error-logs/{$log->id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        expect(ErrorLog::query()->count())->toBe(1);
    });

    test('panel can clear all errors with confirmation', function (): void {
        $this->postJson('/sysadmin/panel/api/error-logs/clear', ['confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 2);

        expect(ErrorLog::query()->count())->toBe(0);
    });

    test('clear without confirmation is rejected', function (): void {
        $this->postJson('/sysadmin/panel/api/error-logs/clear', [])
            ->assertStatus(422);

        expect(ErrorLog::query()->count())->toBe(2);
    });

    test('panel can clear only one source', function (): void {
        $this->postJson('/sysadmin/panel/api/error-logs/clear', [
            'source' => 'frontend',
            'confirm' => true,
        ])->assertOk()->assertJsonPath('data.deleted_count', 1);

        expect(ErrorLog::query()->count())->toBe(1)
            ->and(ErrorLog::query()->sole()->source)->toBe('backend');
    });

    test('non-sysadmin accounts cannot manage error logs', function (): void {
        $player = User::factory()->create(['account_status' => 'active']);
        $log = ErrorLog::query()->firstOrFail();

        $this->actingAs($player, 'sysadmin')
            ->getJson('/sysadmin/panel/api/error-logs')
            ->assertForbidden();

        $this->actingAs($player, 'sysadmin')
            ->deleteJson("/sysadmin/panel/api/error-logs/{$log->id}")
            ->assertForbidden();
    });
});
