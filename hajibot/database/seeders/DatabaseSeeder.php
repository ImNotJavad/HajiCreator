<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Services\SettingService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed idempotent starter categories and baseline settings without dummy accounts.
     */
    public function run(): void
    {
        $categories = [
            ['name' => 'عمومی', 'slug' => 'general', 'sort_order' => 1],
            ['name' => 'آموزشی', 'slug' => 'tutorials', 'sort_order' => 2],
            ['name' => 'ابزار و سورس', 'slug' => 'tools', 'sort_order' => 3],
        ];

        foreach ($categories as $cat) {
            Category::query()->firstOrCreate(
                ['slug' => $cat['slug']],
                ['name' => $cat['name'], 'sort_order' => $cat['sort_order']]
            );
        }

        /** @var SettingService $settings */
        $settings = app(SettingService::class);
        foreach (['site_public_catalog' => 'on', 'status' => 'on'] as $key => $default) {
            if ($settings->get($key) === null) {
                $settings->set($key, $default);
            }
        }
    }
}
