<?php

namespace Database\Seeders;

use App\Models\Advertisement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Three sample banners so the player home carousel has something to show before
 * any real advertiser is set up. The photos are placeholders (Wikimedia Commons
 * pickleball courts); the Super Admin replaces them from Advertisements.
 *
 * Safe to run again: an ad with the same headline is left alone, so edits made
 * in the admin desk are never overwritten.
 */
class AdvertisementSeeder extends Seeder
{
    private const ASSETS = [
        'sample-courtside-play.jpg',
        'sample-evening-doubles.jpg',
        'sample-courts.jpg',
    ];

    public function run(): void
    {
        $disk = Storage::disk((string) config('filesystems.upload_disk', 'public'));
        $source = database_path('seeders/assets/advertisements');

        foreach (self::ASSETS as $file) {
            $path = 'advertisements/'.$file;

            if (! $disk->exists($path) && is_file($source.DIRECTORY_SEPARATOR.$file)) {
                $disk->put($path, (string) file_get_contents($source.DIRECTORY_SEPARATOR.$file));
            }
        }

        $admin = User::query()->where('email', 'admin@courtflex.test')->value('id');
        $startsAt = CarbonImmutable::now()->subDay();

        $samples = [
            [
                'title' => 'Night play under the lights',
                'tagline' => 'Floodlit courts until 11 PM, Monday to Thursday. Members save 20%.',
                'advertiser' => 'Metro Pickleball Club',
                'link_url' => '/venues/metro-pickleball-club',
                'cta_label' => 'See court times',
                'sort_order' => 1,
                'image_path' => 'advertisements/sample-evening-doubles.jpg',
            ],
            [
                'title' => 'New courts just opened',
                'tagline' => 'Four cushioned courts with shaded seating, five minutes from the bridge.',
                'advertiser' => 'The Paddle Co. Court',
                'link_url' => '/venues/lapu-lapu-pickleball-club',
                'cta_label' => 'Book a court',
                'sort_order' => 2,
                'image_path' => 'advertisements/sample-courts.jpg',
            ],
            [
                'title' => 'Beginners welcome, every Sunday',
                'tagline' => 'Free coaching in your first open play session. Paddles provided.',
                'advertiser' => 'Tipolo DinkCourt',
                'link_url' => '/venues/tipolo-dinkcourt',
                'cta_label' => 'Find a session',
                'sort_order' => 3,
                'image_path' => 'advertisements/sample-courtside-play.jpg',
            ],
        ];

        foreach ($samples as $sample) {
            $imagePath = $sample['image_path'];
            unset($sample['image_path']);

            Advertisement::query()->firstOrCreate(
                ['title' => $sample['title']],
                [
                    ...$sample,
                    'image_path' => $imagePath,
                    'is_active' => true,
                    'starts_at' => $startsAt,
                    'ends_at' => null,
                    'created_by' => $admin,
                ],
            );
        }
    }
}
