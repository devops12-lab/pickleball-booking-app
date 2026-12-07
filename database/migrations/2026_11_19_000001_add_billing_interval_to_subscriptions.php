<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->string('billing_interval')->default('month')->after('subscription_plan_id');
        });

        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->string('billing_interval')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->dropColumn('billing_interval');
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('billing_interval');
        });
    }
};
