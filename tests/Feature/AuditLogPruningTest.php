<?php

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('AuditLog Automatic Pruning', function (): void {
    test('model:prune deletes audit_logs older than 90 days and preserves recent records', function (): void {
        config(['audit.retention_days' => 90]);

        $expiredOld = AuditLog::create([
            'action' => 'auth.success',
            'entity_type' => 'user',
            'entity_id' => 1,
        ]);
        $expiredOld->forceFill(['created_at' => now()->subDays(120)])->save();

        $expiredBoundary = AuditLog::create([
            'action' => 'auth.success',
            'entity_type' => 'user',
            'entity_id' => 2,
        ]);
        $expiredBoundary->forceFill(['created_at' => now()->subDays(91)])->save();

        $recentBoundary = AuditLog::create([
            'action' => 'auth.success',
            'entity_type' => 'user',
            'entity_id' => 3,
        ]);
        $recentBoundary->forceFill(['created_at' => now()->subDays(89)])->save();

        $today = AuditLog::create([
            'action' => 'auth.success',
            'entity_type' => 'user',
            'entity_id' => 4,
        ]);

        $this->artisan('model:prune', ['--model' => [AuditLog::class]])
            ->assertSuccessful();

        $this->assertDatabaseMissing('audit_logs', ['id' => $expiredOld->id]);
        $this->assertDatabaseMissing('audit_logs', ['id' => $expiredBoundary->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $recentBoundary->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $today->id]);
    });

    test('model:prune respects a custom configured retention window', function (): void {
        config(['audit.retention_days' => 30]);

        $olderThan30 = AuditLog::create([
            'action' => 'booking.created',
            'entity_type' => 'booking',
            'entity_id' => 10,
        ]);
        $olderThan30->forceFill(['created_at' => now()->subDays(31)])->save();

        $within30 = AuditLog::create([
            'action' => 'booking.created',
            'entity_type' => 'booking',
            'entity_id' => 11,
        ]);
        $within30->forceFill(['created_at' => now()->subDays(15)])->save();

        $this->artisan('model:prune', ['--model' => [AuditLog::class]])
            ->assertSuccessful();

        $this->assertDatabaseMissing('audit_logs', ['id' => $olderThan30->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $within30->id]);
    });

    test('model:prune --pretend reports prunable records without deleting them', function (): void {
        config(['audit.retention_days' => 90]);

        $expired = AuditLog::create([
            'action' => 'auth.failed',
            'entity_type' => 'user',
            'entity_id' => 20,
        ]);
        $expired->forceFill(['created_at' => now()->subMonths(4)])->save();

        $this->artisan('model:prune', [
            '--model' => [AuditLog::class],
            '--pretend' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('audit_logs', ['id' => $expired->id]);
    });
});
