<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // Organizer accounts are reviewed like venues: the account exists but
            // cannot sign in until a Super Admin approves it.
            $table->string('organizer_status')->nullable()->index()->after('account_status');
            $table->timestamp('organizer_approved_at')->nullable()->after('organizer_status');
        });

        Schema::create('organizer_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('community_name');
            $table->string('community_type', 20)->default('club');
            $table->string('city');
            $table->string('province');
            $table->text('about');
            $table->text('experience')->nullable();
            $table->string('social_link')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizer_applications');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['organizer_status', 'organizer_approved_at']);
        });
    }
};
