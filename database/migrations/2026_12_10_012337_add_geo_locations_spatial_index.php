<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('geo_locations', function (Blueprint $table): void {
            $table->index(['level', 'lat', 'lng'], 'geo_locations_level_lat_lng_index');
        });
    }

    public function down(): void
    {
        Schema::table('geo_locations', function (Blueprint $table): void {
            $table->dropIndex('geo_locations_level_lat_lng_index');
        });
    }
};
