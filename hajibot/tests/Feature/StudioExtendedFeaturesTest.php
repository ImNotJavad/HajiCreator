<?php

namespace Tests\Feature;

use App\Models\BotBroadcast;
use App\Models\BotMember;
use App\Models\BotNode;
use App\Models\BotSupportMessage;
use App\Models\CoinOrder;
use App\Models\User;
use App\Services\AiResponderService;
use App\Services\MultiBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StudioExtendedFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_studio_node_update_cycle_guard_toggle_duplicate_and_tree_view(): void
    {
        $alice = User::query()->create(['name' => 'Alice', 'email' => 'alice-tree@test.com', 'password' => 'secret123']);
        $bob = User::query()->create(['name' => 'Bob', 'email' => 'bob-tree@test.com', 'password' => 'secret123']);

        $bot = app(MultiBotService::class)->createBot($alice, [
            'name' => 'ربات ویرایشگر',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];

        $sub = BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => 'منوی اول',
            'node_type' => 'submenu',
            'display_mode' => 'reply',
            'row_order' => 0,
        ]);
        $leaf = BotNode::query()->create([
            'bot_id' => $bot->id,
            'parent_id' => $sub->id,
            'title' => 'محتوای اصلی',
            'node_type' => 'message',
            'display_mode' => 'reply',
            'response_text' => 'متن قدیم',
            'clicks_count' => 7,
            'row_order' => 0,
        ]);

        // جلوگیری از والد چرخه‌ای (انتخاب فرزند به‌عنوان والد والد یا خود گره)
        $this->actingAs($alice)->put("/studio/bots/{$bot->id}/nodes/{$sub->id}", [
            'parent_id' => $leaf->id,
            'title' => 'منوی اول',
            'node_type' => 'submenu',
            'display_mode' => 'reply',
        ])->assertSessionHasErrors('parent_id');

        // ویرایش کامل گره
        $this->actingAs($alice)->put("/studio/bots/{$bot->id}/nodes/{$leaf->id}", [
            'parent_id' => $sub->id,
            'title' => 'محتوای ویرایش‌شده',
            'node_type' => 'message',
            'display_mode' => 'inline',
            'response_text' => 'متن جدید عالی',
            'coin_cost' => 5,
            'row_order' => 2,
            'is_active_edit' => '1',
            'is_active' => '1',
        ])->assertRedirect();

        $leaf->refresh();
        $this->assertSame('محتوای ویرایش‌شده', $leaf->title);
        $this->assertSame('inline', $leaf->display_mode);
        $this->assertSame(5, $leaf->coin_cost);

        // توقف / فعال‌سازی گره
        $this->actingAs($alice)->post("/studio/bots/{$bot->id}/nodes/{$leaf->id}/toggle")->assertRedirect();
        $this->assertFalse($leaf->fresh()->is_active);
        $this->actingAs($alice)->post("/studio/bots/{$bot->id}/nodes/{$leaf->id}/toggle")->assertRedirect();
        $this->assertTrue($leaf->fresh()->is_active);

        // کپی گره (با ریست شمارنده کلیک)
        $this->actingAs($alice)->post("/studio/bots/{$bot->id}/nodes/{$leaf->id}/duplicate")->assertRedirect();
        $copy = BotNode::query()->where('bot_id', $bot->id)->where('title', 'محتوای ویرایش‌شده (کپی)')->firstOrFail();
        $this->assertSame(0, $copy->clicks_count);

        // نمای درختی در صفحه استودیو رندر شود
        $this->actingAs($alice)->get("/studio/bots/{$bot->id}")
            ->assertOk()
            ->assertSee('نمای درختی')
            ->assertSee('محتوای ویرایش‌شده');

        // جلوگیری از IDOR توسط کاربر دیگر
        $this->actingAs($bob)->put("/studio/bots/{$bot->id}/nodes/{$leaf->id}", [
            'title' => 'هک',
            'node_type' => 'message',
            'display_mode' => 'reply',
        ])->assertStatus(403);
        $this->actingAs($bob)->post("/studio/bots/{$bot->id}/nodes/{$leaf->id}/toggle")->assertStatus(403);
        $this->actingAs($bob)->post("/studio/bots/{$bot->id}/nodes/{$leaf->id}/duplicate")->assertStatus(403);
    }

    public function test_child_bot_members_crm_broadcasts_and_support_inbox_with_idor(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 445566, 'username' => 'crm_demo_bot', 'message_id' => 88]]),
        ]);

        $owner = User::query()->create(['name' => 'CRM Owner', 'email' => 'crm@test.com', 'password' => 'secret123']);
        $intruder = User::query()->create(['name' => 'Intruder', 'email' => 'bad@test.com', 'password' => 'secret123']);

        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'ربات باشگاه مشتریان',
            'template_slug' => 'creator_pro',
            'bot_token' => '445566:AAEEFFGGHHIIJJKKLLMMNNOOPP',
            'is_sandbox' => false,
        ])['bot'];

        $mRich = BotMember::query()->create([
            'bot_id' => $bot->id,
            'user_telegram_id' => 6001,
            'name' => 'سارا',
            'coins' => 50,
            'is_banned' => false,
        ]);
        $mPoor = BotMember::query()->create([
            'bot_id' => $bot->id,
            'user_telegram_id' => 6002,
            'name' => 'امیر',
            'coins' => 0,
            'is_banned' => false,
        ]);
        $mBanned = BotMember::query()->create([
            'bot_id' => $bot->id,
            'user_telegram_id' => 6003,
            'name' => 'مسدود',
            'coins' => 100,
            'is_banned' => true,
        ]);
        $bot->forceFill(['members_count' => 3])->save();

        // تنظیم سکه/امتیاز عضو + جلوگیری از IDOR
        $this->actingAs($intruder)->post("/studio/bots/{$bot->id}/members/{$mPoor->id}/adjust", ['coin_delta' => 500])->assertStatus(403);
        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/members/{$mPoor->id}/adjust", [
            'coin_delta' => 0,
            'score_delta' => 12,
        ])->assertRedirect();
        $this->assertSame(12, $mPoor->fresh()->score);

        // ارسال پیام همگانی هدفمند فقط برای اعضای دارای سکه غیرمسدود -> صف‌گذاری در Rust Engine
        config(['hajibot.engine.url' => 'http://rust-engine.test:8088']);
        Http::fake([
            'http://rust-engine.test:8088/internal/v1/broadcasts/child/*/trigger' => Http::response(['ok' => true, 'queued' => true], 202),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 778899, 'username' => 'ai_demo_bot', 'message_id' => 99]]),
        ]);

        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/broadcasts", [
            'audience' => 'with_coins',
            'message_text' => 'سلام اعضای VIP!',
            'button_text' => 'وب‌سایت',
            'button_url' => 'https://example.com',
        ])->assertRedirect();

        $bc = BotBroadcast::query()->where('bot_id', $bot->id)->firstOrFail();
        $this->assertSame(1, $bc->total_targets);
        $this->assertSame('pending', $bc->status);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), "/internal/v1/broadcasts/child/{$bc->id}/trigger"));

        // پیام پشتیبانی ثبت‌شده -> پاسخ از استودیو با بررسی IDOR و ارسال به تلگرام
        $supMsg = BotSupportMessage::query()->create([
            'bot_id' => $bot->id,
            'bot_member_id' => $mRich->id,
            'sender_role' => 'member',
            'body' => 'سفارش من کی آماده می‌شود؟',
            'is_read' => false,
        ]);

        $this->actingAs($intruder)->post("/studio/bots/{$bot->id}/support/{$supMsg->id}/reply", ['reply_text' => 'هک'])->assertStatus(403);
        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/support/{$supMsg->id}/reply", [
            'reply_text' => 'سلام سارا، هم‌اکنون پردازش شد.',
        ])->assertRedirect();

        $this->assertTrue($supMsg->fresh()->is_read);
        $this->assertDatabaseHas('bot_support_messages', [
            'bot_id' => $bot->id,
            'bot_member_id' => $mRich->id,
            'sender_role' => 'owner',
            'body' => 'سلام سارا، هم‌اکنون پردازش شد.',
        ]);
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/sendMessage')
            && (int) ($r->data()['chat_id'] ?? 0) === 6001
            && str_contains((string) ($r->data()['text'] ?? ''), 'هم‌اکنون پردازش شد'));
    }

    public function test_ai_responder_node_with_gemini_interactions_and_sandbox_preview(): void
    {
        $turn = 0;
        config(['hajibot.engine.url' => 'http://rust-engine.test:8088']);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => function () use (&$turn) {
                $turn++;

                return Http::response([
                    'id' => 'v1_int_turn_'.$turn,
                    'status' => 'completed',
                    'steps' => [
                        [
                            'type' => 'model_output',
                            'content' => [
                                ['type' => 'text', 'text' => $turn === 1 ? 'سلام! من هوش مصنوعی ربات هستم.' : 'نام شما علی است.'],
                            ],
                        ],
                    ],
                ], 200);
            },
            'http://rust-engine.test:8088/internal/v1/simulate/child/*' => Http::response([
                'ok' => true,
                'mode' => 'sandbox',
                'duration_ms' => 2,
                'calls' => [['method' => 'sendMessage', 'params' => ['text' => '[پیش‌نمایش شبیه‌ساز AI • gemini-4-hydrogen]'], 'sandbox' => true]],
                'member_state' => ['coins' => 20, 'step' => 'child_ai', 'current_menu_id' => null],
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 778899, 'username' => 'ai_demo_bot', 'message_id' => 99]]),
        ]);

        $owner = User::query()->create(['name' => 'AI Maker', 'email' => 'ai@test.com', 'password' => 'secret123']);
        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'ربات هوش مصنوعی',
            'template_slug' => 'blank',
            'bot_token' => '778899:AAEEFFGGHHIIJJKKLLMMNNOOPP',
            'is_sandbox' => false,
        ])['bot'];

        // ذخیره کلید اختصاصی Gemini به‌صورت رمزنگاری‌شده در تنظیمات ربات
        $this->actingAs($owner)->put("/studio/bots/{$bot->id}", [
            'name' => 'ربات هوش مصنوعی',
            'ai_api_key' => 'AIzaTestSecretKey123456',
            'is_active' => '1',
        ])->assertRedirect();

        $bot->refresh();
        $this->assertNotEmpty($bot->setting('ai_api_key_enc'));
        $this->assertNotSame('AIzaTestSecretKey123456', $bot->setting('ai_api_key_enc'));

        // ساخت گره ai_chat
        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/nodes", [
            'title' => 'دستیار هوشمند Gemini',
            'node_type' => 'ai_chat',
            'display_mode' => 'reply',
            'ai_model' => 'gemini-4-hydrogen',
            'ai_system_prompt' => 'پشتیبان فارسی فروشگاه باش.',
            'ai_max_tokens' => 600,
            'ai_turn_cost' => 2,
        ])->assertRedirect();

        $node = BotNode::query()->where('bot_id', $bot->id)->where('node_type', 'ai_chat')->firstOrFail();

        // بررسی سرویس AiResponderService با Gemini Interactions API و previous_interaction_id
        $ai = app(AiResponderService::class);
        $r1 = $ai->reply($bot, $node, 'سلام اسم من علی است');
        $this->assertTrue($r1['ok']);
        $this->assertSame('v1_int_turn_1', $r1['interaction_id']);

        $r2 = $ai->reply($bot, $node, 'اسم من چی بود؟', $r1['interaction_id']);
        $this->assertTrue($r2['ok']);
        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'generativelanguage.googleapis.com/v1beta/interactions')
            && $r->header('x-goog-api-key')[0] === 'AIzaTestSecretKey123456'
            && ($r->data()['model'] ?? '') === 'gemini-4-hydrogen'
            && ($r->data()['previous_interaction_id'] ?? null) === 'v1_int_turn_1');

        // تست شبیه‌ساز سندباکس از طریق پل موتور Rust
        $sbxBot = app(MultiBotService::class)->createBot($owner, ['name' => 'AI سندباکس', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];
        $simRes = $this->actingAs($owner)->postJson("/studio/bots/{$sbxBot->id}/simulator/dispatch", [
            'mode' => 'sandbox',
            'dry_run' => true,
            'input_type' => 'text',
            'text' => 'سلام تستی',
        ])->assertOk();

        $this->assertStringContainsString('پیش‌نمایش شبیه‌ساز AI', (string) ($simRes->json('calls.0.params.text') ?? ''));
    }

    public function test_online_coin_gateway_sandbox_and_zarinpal_with_idempotency(): void
    {
        $alice = User::query()->create(['name' => 'Buyer', 'email' => 'pay-alice@test.com', 'password' => 'secret123']);
        $bob = User::query()->create(['name' => 'Other', 'email' => 'pay-bob@test.com', 'password' => 'secret123']);

        // ۱. شروع پرداخت آنلاین با درایور پیش‌فرض Sandbox
        $resp = $this->actingAs($alice)->post('/coins/orders', [
            'package' => 'bronze',
            'payment_method' => 'gateway',
        ]);
        $order = CoinOrder::query()->where('user_id', $alice->id)->latest('id')->firstOrFail();
        $this->assertNotEmpty($order->authority);
        $this->assertSame('sandbox', $order->gateway);
        $resp->assertRedirect(route('coins.gateway.sandbox', $order->authority));

        // محافظت از سفارش در برابر کاربر دیگر
        $this->actingAs($bob)->get(route('coins.gateway.sandbox', $order->authority))->assertStatus(404);

        // تایید پرداخت در صفحه سندباکس -> شارژ ۱۰۰ سکه (۵۰ -> ۱۵۰)
        $this->actingAs($alice)->get(route('coins.gateway.sandbox', $order->authority))->assertOk()->assertSee('تایید پرداخت موفق');
        $this->actingAs($alice)->post(route('coins.gateway.sandbox.submit', $order->authority), ['action' => 'ok'])
            ->assertRedirect(route('coins.index'));

        $this->assertSame('approved', $order->fresh()->status);
        $this->assertNotEmpty($order->fresh()->ref_id);
        $this->assertSame(150, $alice->fresh()->coins);

        // فراخوانی تکراری callback نباید سکه را دوباره شارژ کند (Idempotency)
        $this->actingAs($alice)->get(route('coins.gateway.callback', ['Authority' => $order->authority, 'Status' => 'OK']))
            ->assertRedirect(route('coins.index'));
        $this->assertSame(150, $alice->fresh()->coins);

        // ۲. تست درایور زرین‌پال با Http::fake و مبلغ ریالی دقیق
        config([
            'hajibot.gateway.driver' => 'zarinpal',
            'hajibot.gateway.zarinpal_merchant_id' => '00000000-0000-0000-0000-000000000001',
            'hajibot.gateway.zarinpal_sandbox' => true,
        ]);

        Http::fake([
            'https://sandbox.zarinpal.com/pg/v4/payment/request.json' => Http::response([
                'data' => ['code' => 100, 'authority' => 'A0000000000000000000000000000999'],
            ], 200),
            'https://sandbox.zarinpal.com/pg/v4/payment/verify.json' => Http::response([
                'data' => ['code' => 100, 'ref_id' => 987654321],
            ], 200),
        ]);

        $zpInit = $this->actingAs($alice)->post('/coins/orders', [
            'package' => 'silver',
            'payment_method' => 'gateway',
        ]);
        $zpInit->assertRedirect('https://sandbox.zarinpal.com/pg/StartPay/A0000000000000000000000000000999');

        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), 'payment/request.json')
            && ($r->data()['amount'] ?? 0) === 500000); // 50,000 تومان = 500,000 ریال

        $this->actingAs($alice)->get(route('coins.gateway.callback', [
            'Authority' => 'A0000000000000000000000000000999',
            'Status' => 'OK',
        ]))->assertRedirect(route('coins.index'));

        $this->assertSame(450, $alice->fresh()->coins); // 150 + 300
        $this->assertDatabaseHas('coin_orders', [
            'authority' => 'A0000000000000000000000000000999',
            'status' => 'approved',
            'ref_id' => '987654321',
        ]);
    }
}
