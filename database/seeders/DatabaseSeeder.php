<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            PlatformAdminSeeder::class,
            AdminSeeder::class,
            GeoLocationSeeder::class,
            LegalDocumentsSeeder::class,
        ]);
    }
}
