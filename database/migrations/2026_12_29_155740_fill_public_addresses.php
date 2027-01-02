<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Gives records from before an address. Safe to stop and run again: it only
 * touches records without one, and can be repeated later with `addresses:fill`.
 */
return new class extends Migration
{
    /** Each batch saves by itself, so a stopped run keeps what it did. */
    public $withinTransaction = false;

    public function up(): void
    {
        Artisan::call('addresses:fill');
    }

    public function down(): void
    {
        // The addresses go with their columns.
    }
};
