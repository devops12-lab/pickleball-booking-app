<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Names for page addresses, so links stop showing database numbers.
 *
 * Only adds empty columns: the numbers stay the keys, and versions of the app
 * from before this keep working. Open play sessions already have a `slug`.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: int}> */
    private const array COLUMNS = [
        'courts' => ['slug', 120],
        'bookings' => ['public_id', 32],
        'matches' => ['public_id', 32],
        'users' => ['public_id', 32],
        'feed_posts' => ['public_id', 32],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => [$column, $length]) {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $blueprint) use ($column, $length): void {
                    $blueprint->string($column, $length)->nullable()->unique();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => [$column]) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                    $blueprint->dropUnique([$column]);
                    $blueprint->dropColumn($column);
                });
            }
        }
    }
};
