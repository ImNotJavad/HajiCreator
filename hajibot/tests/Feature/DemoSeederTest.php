<?php

namespace Tests\Feature;

use App\Models\BotListing;
use App\Models\DailyStat;
use App\Models\ManagedBot;
use App\Models\MediaBundle;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_is_idempotent_and_populates_sandbox_workspace(): void
    {
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $owner = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->first();
        $this->assertNotNull($owner);
        $this->assertSame('owner', $owner->role);

        $shopBot = ManagedBot::query()->where('username', 'hajicreator_shop_demo')->first();
        $this->assertNotNull($shopBot);
        $this->assertTrue($shopBot->is_sandbox);
        $this->assertGreaterThan(0, $shopBot->nodes()->count());

        $this->assertSame(1, BotListing::query()->where('status', 'active')->count());
        $this->assertSame(3, MediaBundle::query()->publiclyVisible()->count());
        $this->assertSame(14, DailyStat::query()->count());

        // Demo owner can open Studio, Simulator, Marketplace, and Admin cleanly
        $this->actingAs($owner)->get('/')->assertOk();
        $this->actingAs($owner)->get('/studio')->assertOk();
        $this->actingAs($owner)->get("/studio/bots/{$shopBot->id}")->assertOk();
        $this->actingAs($owner)->get("/studio/bots/{$shopBot->id}/simulator")->assertOk();
        $this->actingAs($owner)->get('/marketplace')->assertOk();
        $this->actingAs($owner)->get('/admin')->assertOk();
    }

    public function test_demo_seeder_refuses_to_run_in_production(): void
    {
        $prevEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->expectException(\RuntimeException::class);
            (new DemoSeeder)->run();
        } finally {
            $this->app['env'] = $prevEnv;
        }
    }
}
