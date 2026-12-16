<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sync_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->string('device_name', 120)->nullable();
            $table->string('platform', 40)->nullable();
            $table->string('app_version', 40)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'device_id']);
            $table->index(['device_id']);
        });

        Schema::create('sync_checkpoints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->unsignedInteger('permission_version')->default(1);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'device_id']);
        });

        Schema::create('sync_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->string('client_operation_id', 64);
            $table->string('idempotency_key', 100)->unique();
            $table->string('entity_type', 50);
            $table->string('entity_id', 64)->nullable();
            $table->string('client_temp_id', 64)->nullable();
            $table->string('operation', 16);
            $table->unsignedInteger('base_version')->nullable();
            $table->json('payload');
            $table->string('status', 24);
            $table->json('result_payload')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'device_id', 'created_at']);
            $table->index(['user_id', 'client_temp_id']);
            $table->index(['entity_type', 'entity_id']);
            $table->index(['status']);
        });

        Schema::create('sync_change_logs', function (Blueprint $table): void {
            $table->bigIncrements('sequence');
            $table->string('entity_type', 50);
            $table->string('entity_id', 64);
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action', 16);
            $table->unsignedInteger('version')->default(1);
            $table->json('payload_snapshot')->nullable();
            $table->string('origin_device_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'sequence']);
            $table->index(['tenant_id', 'sequence']);
            $table->index(['user_id', 'sequence']);
            $table->index(['entity_type', 'entity_id']);
        });

        Schema::create('sync_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->foreignId('sync_operation_id')->nullable()->constrained('sync_operations')->nullOnDelete();
            $table->string('entity_type', 50);
            $table->string('entity_id', 64);
            $table->string('reason', 64);
            $table->unsignedInteger('local_version')->nullable();
            $table->unsignedInteger('server_version')->nullable();
            $table->json('local_payload');
            $table->json('server_payload');
            $table->string('status', 32)->default('open');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['tenant_id', 'status']);
            $table->index(['entity_type', 'entity_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_conflicts');
        Schema::dropIfExists('sync_change_logs');
        Schema::dropIfExists('sync_operations');
        Schema::dropIfExists('sync_checkpoints');
        Schema::dropIfExists('sync_devices');
    }
};
