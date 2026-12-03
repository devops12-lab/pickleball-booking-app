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
            DemoDataSeeder::class,
            DemoPlayerProfileSeeder::class,
            DemoVenuePinSeeder::class,
            DemoSubscriptionSeeder::class,
            GeoLocationSeeder::class,
            DemoShowcaseSeeder::class,
            AdvertisementSeeder::class,
        ]);
    }
}
