<?php

namespace Tests\Feature;

use App\Models\BotNode;
use App\Models\Broadcast;
use App\Models\ManagedBot;
use App\Models\User;
use App\Services\BroadcastService;
use App\Services\MultiBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RustEngineBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hajibot.engine.url' => 'http://rust-engine.test:8088',
            'hajibot.engine.secret' => 'bridge-secret-xyz',
            'hajibot.bot.install_key' => 'bridge-secret-xyz',
            'hajibot.bot.token' => '123456:MasterTokenForTest123456',
        ]);
    }

    public function test_webhooks_forward_cleanly_to_rust_engine_with_secret_header_and_size_guard(): void
    {
        Http::fake([
            'http://rust-engine.test:8088/bot/webhook' => fn (ClientRequest $r) => ($r->header('X-Telegram-Bot-Api-Secret-Token')[0] ?? '') === 'valid-sec'
                ? Http::response(['ok' => true], 200)
                : Http::response(['ok' => false, 'error' => 'forbidden'], 403),
            'http://rust-engine.test:8088/bot/webhook/uuid-123' => fn (ClientRequest $r) => ($r->header('X-Telegram-Bot-Api-Secret-Token')[0] ?? '') === 'child-sec'
                ? Http::response(['ok' => true], 200)
                : Http::response(['ok' => false, 'error' => 'forbidden'], 403),
        ]);

        // Master webhook secret rejection & acceptance
        $this->postJson('/bot/webhook', ['update_id' => 1], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])
            ->assertStatus(403);
        $this->postJson('/bot/webhook', ['update_id' => 1], ['X-Telegram-Bot-Api-Secret-Token' => 'valid-sec'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        // Child webhook secret rejection & acceptance
        $this->postJson('/bot/webhook/uuid-123', ['update_id' => 2], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])
            ->assertStatus(403);
        $this->postJson('/bot/webhook/uuid-123', ['update_id' => 2], ['X-Telegram-Bot-Api-Secret-Token' => 'child-sec'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        // Oversized payload rejected before hitting Rust
        $huge = str_repeat('a', 1048577);
        $this->call('POST', '/bot/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $huge)
            ->assertStatus(413);
    }

    public function test_master_and_studio_simulators_delegate_to_rust_internal_api(): void
    {
        Http::fake([
            'http://rust-engine.test:8088/internal/v1/simulate/master' => Http::response([
                'ok' => true,
                'mode' => 'sandbox',
                'duration_ms' => 2,
                'calls' => [['method' => 'sendMessage', 'params' => ['text' => 'سلام از Rust'], 'sandbox' => true]],
                'user_state' => ['telegram_id' => 999000111, 'role' => 'user', 'step' => null],
            ], 200),
            'http://rust-engine.test:8088/internal/v1/simulate/child/*' => Http::response([
                'ok' => true,
                'mode' => 'sandbox',
                'duration_ms' => 1,
                'calls' => [['method' => 'sendMessage', 'params' => ['text' => 'پاسخ ربات فرزند از Rust'], 'sandbox' => true]],
                'member_state' => ['coins' => 20, 'step' => null, 'current_menu_id' => null],
            ], 200),
        ]);

        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'role' => 'owner']);
        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'ربات تست هیبرید',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];

        $this->actingAs($owner)
            ->postJson('/admin/simulator/dispatch', [
                'mode' => 'sandbox',
                'actor' => 'user',
                'input_type' => 'text',
                'text' => '/start',
            ])
            ->assertOk()
            ->assertJsonPath('calls.0.params.text', 'سلام از Rust');

        $this->actingAs($owner)
            ->postJson("/studio/bots/{$bot->id}/simulator/dispatch", [
                'mode' => 'sandbox',
                'input_type' => 'text',
                'text' => '/start',
            ])
            ->assertOk()
            ->assertJsonPath('calls.0.params.text', 'پاسخ ربات فرزند از Rust');

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), '/internal/v1/simulate/master')
            && ($r->header('X-Haji-Engine-Secret')[0] ?? '') === 'bridge-secret-xyz');
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), "/internal/v1/simulate/child/{$bot->id}")
            && ($r->header('X-Haji-Engine-Secret')[0] ?? '') === 'bridge-secret-xyz');
    }

    public function test_broadcasts_maintenance_and_cache_invalidation_trigger_rust_engine(): void
    {
        config(['hajibot.engine.notify_in_tests' => true]);

        Http::fake([
            'http://rust-engine.test:8088/internal/v1/broadcasts/master/*/trigger' => Http::response(['ok' => true, 'queued' => true], 202),
            'http://rust-engine.test:8088/internal/v1/maintenance/daily-stats' => Http::response([
                'ok' => true,
                'task' => 'daily-stats',
                'date_jalali' => '1405/09/21',
                'total_users' => 5,
            ], 200),
            'http://rust-engine.test:8088/internal/v1/cache/invalidate' => Http::response(['ok' => true], 200),
            'http://rust-engine.test:8088/internal/v1/metrics' => Http::response([
                'ok' => true,
                'engine' => 'HajiEngine Rust 1.0.0-beta.1',
                'webhooks_handled' => 42,
            ], 200),
        ]);

        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'role' => 'owner']);
        $bot = ManagedBot::query()->forceCreate([
            'uuid' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'name' => 'CacheBot',
            'username' => 'cache_bot',
            'webhook_secret' => 'sec',
            'is_active' => true,
        ]);

        // Model mutation invalidates Rust cache
        BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => 'منو ۱',
            'node_type' => 'message',
            'display_mode' => 'reply',
            'response_text' => 'سلام',
        ]);
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/internal/v1/cache/invalidate')
            && (int) ($r->data()['bot_id'] ?? 0) === $bot->id);

        // Broadcast triggers Rust async worker
        $bc = app(BroadcastService::class)->start($owner, 'web_text', 'اطلاعیه همگانی Rust');
        $this->assertInstanceOf(Broadcast::class, $bc);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), "/internal/v1/broadcasts/master/{$bc->id}/trigger"));

        // Maintenance delegates to Rust
        $this->actingAs($owner)
            ->post('/admin/settings/maintenance', ['task' => 'stats'])
            ->assertRedirect();
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/internal/v1/maintenance/daily-stats'));

        // Health endpoint reports hybrid architecture + Rust metrics
        $this->getJson('/health?key=bridge-secret-xyz')
            ->assertOk()
            ->assertJsonPath('architecture', 'hybrid-rust-laravel')
            ->assertJsonPath('rust_engine.webhooks_handled', 42);
    }
}
