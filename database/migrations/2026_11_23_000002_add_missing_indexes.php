<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->index('email_verified_at');
        });

        Schema::table('sessions', function (Blueprint $table): void {
            $table->index('ip_address');
        });

        Schema::table('tournament_categories', function (Blueprint $table): void {
            $table->index('division');
            $table->index('skill_level');
        });

        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->index('due_at');
            $table->index('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->dropIndex(['paid_at']);
            $table->dropIndex(['due_at']);
        });

        Schema::table('tournament_categories', function (Blueprint $table): void {
            $table->dropIndex(['skill_level']);
            $table->dropIndex(['division']);
        });

        Schema::table('sessions', function (Blueprint $table): void {
            $table->dropIndex(['ip_address']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['email_verified_at']);
        });
    }
};
