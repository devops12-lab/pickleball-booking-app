<?php

use App\Models\DatabaseBackupSchedule;
use App\Services\DatabaseBackupScheduleService;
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
        Schema::table('database_backup_schedules', function (Blueprint $table): void {
            $table->unsignedTinyInteger('month_of_year')->nullable()->after('day_of_month');
            $table->string('execution_time', 5)->default('02:00')->change();
            $table->string('timezone', 64)->default('Asia/Manila')->change();
        });

        if (DatabaseBackupSchedule::query()->exists()) {
            $service = app(DatabaseBackupScheduleService::class);
            $timezone = (string) config('database-backup.timezone', 'Asia/Manila');

            DatabaseBackupSchedule::query()->get()->each(function (DatabaseBackupSchedule $schedule) use ($service, $timezone): void {
                $configuredTime = (string) config("database-backup.schedules.{$schedule->frequency->value}.time", '02:00');

                $schedule->execution_time = $service->normalizeTime($configuredTime);
                $schedule->timezone = $timezone;
                $schedule->next_run_at = $service->nextRunAt($schedule);
                $schedule->save();
            });

            $service->ensureDefaults();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DatabaseBackupSchedule::query()->where('frequency', 'yearly')->delete();

        Schema::table('database_backup_schedules', function (Blueprint $table): void {
            $table->dropColumn('month_of_year');
            $table->string('execution_time', 5)->default('01:00')->change();
            $table->string('timezone', 64)->default('UTC')->change();
        });
    }
};
