<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additional domain tables that need optimistic concurrency version columns
     * for Organizer Run Console and offline preference sync.
     *
     * @var list<string>
     */
    private const array VERSION_TABLES = [
        'open_play_matches',
        'open_play_teams',
        'notification_preferences',
        'court_blocked_schedules',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('sync_uploads')) {
            Schema::create('sync_uploads', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('device_id', 64);
                $table->string('client_upload_id', 64);
                $table->string('idempotency_key', 100)->unique();
                $table->string('entity_type', 50);
                $table->string('entity_id', 64)->nullable();
                $table->string('original_name', 255);
                $table->string('mime_type', 100);
                $table->unsignedBigInteger('size_bytes');
                $table->string('sha256', 64)->nullable();
                $table->string('disk', 32)->default('public');
                $table->string('storage_path', 512)->nullable();
                $table->string('status', 24)->default('stored');
                $table->text('error_message')->nullable();
                $table->timestamp('uploaded_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'device_id']);
                $table->index(['user_id', 'client_upload_id']);
                $table->index(['entity_type', 'entity_id']);
            });
        }

        if (Schema::hasTable('sync_devices') && ! Schema::hasColumn('sync_devices', 'revoked_at')) {
            Schema::table('sync_devices', function (Blueprint $table): void {
                $table->timestamp('revoked_at')->nullable()->after('last_seen_at');
            });
        }

        foreach (self::VERSION_TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'version')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedInteger('version')->default(1);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::VERSION_TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'version')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('version');
            });
        }

        if (Schema::hasTable('sync_devices') && Schema::hasColumn('sync_devices', 'revoked_at')) {
            Schema::table('sync_devices', function (Blueprint $table): void {
                $table->dropColumn('revoked_at');
            });
        }

        Schema::dropIfExists('sync_uploads');
    }
};
