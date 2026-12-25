<?php

namespace Tests\Feature;

use App\Models\BotListing;
use App\Models\BotNode;
use App\Models\ManagedBot;
use App\Models\User;
use App\Services\CoinEconomyService;
use App\Services\MultiBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MultiBotCreatorPlatformTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_bots_build_nested_menus_and_block_idor(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => fn (ClientRequest $r) => str_ends_with($r->url(), '/getMe')
                ? Http::response(['ok' => true, 'result' => ['id' => 555000, 'username' => 'my_shop_bot']])
                : Http::response(['ok' => true, 'result' => true]),
        ]);

        $alice = User::query()->create(['name' => 'Alice', 'email' => 'alice@test.com', 'password' => 'secret123']);
        $bob = User::query()->create(['name' => 'Bob', 'email' => 'bob@test.com', 'password' => 'secret123']);

        // ربات ۱ با قالب کامل بدون توکن (آزمایشی)
        $this->actingAs($alice)->post('/studio/bots', [
            'name' => 'ربات اول',
            'template_slug' => 'creator_pro',
            'is_sandbox' => '1',
        ])->assertRedirect();

        $bot1 = ManagedBot::query()->where('owner_id', $alice->id)->firstOrFail();
        $this->assertTrue($bot1->nodes()->where('node_type', 'submenu')->exists());

        // ربات ۲ با توکن BotFather (وب‌هوک خودکار ست می‌شود)
        $this->actingAs($alice)->post('/studio/bots', [
            'name' => 'فروشگاه آلیس',
            'template_slug' => 'uploader_vip',
            'bot_token' => '555000:AAEEFFGGHHIIJJKKLLMMNNOOPP',
        ])->assertRedirect();

        $bot2 = ManagedBot::query()->where('username', 'my_shop_bot')->firstOrFail();
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/setWebhook')
            && str_contains((string) ($r->data()['url'] ?? ''), $bot2->uuid));

        // ربات ۳ فراتر از سهمیه رایگان (۲ اسلات) نیاز به ۴۰ سکه دارد (موجودی اولیه ۵۰ -> کسر ۴۰ سکه)
        $this->actingAs($alice)->post('/studio/bots', [
            'name' => 'ربات سوم پولی',
            'template_slug' => 'blank',
            'is_sandbox' => '1',
        ])->assertRedirect();
        $this->assertSame(10, $alice->fresh()->coins);

        // ربات ۴ با موجودی ۱۰ سکه باید رد شود
        $this->actingAs($alice)->post('/studio/bots', [
            'name' => 'ربات چهارم',
            'template_slug' => 'blank',
            'is_sandbox' => '1',
        ])->assertSessionHasErrors('bot_token');

        // تست IDOR: باب به هیچ‌وجه نباید بتواند ربات آلیس را ببیند، ویرایش یا شبیه‌سازی کند
        $this->actingAs($bob)->get("/studio/bots/{$bot1->id}")->assertStatus(403);
        $this->actingAs($bob)->post("/studio/bots/{$bot1->id}/nodes", [
            'title' => 'هک',
            'node_type' => 'message',
            'display_mode' => 'reply',
        ])->assertStatus(403);
        $this->actingAs($bob)->postJson("/studio/bots/{$bot1->id}/simulator/dispatch", [
            'mode' => 'sandbox',
            'input_type' => 'text',
            'text' => '/start',
        ])->assertStatus(403);
    }

    public function test_child_bot_webhook_nested_menus_channel_lock_coins_and_blueprint(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => fn (ClientRequest $r) => str_ends_with($r->url(), '/getMe')
                ? Http::response(['ok' => true, 'result' => ['id' => 777888, 'username' => 'tree_demo_bot']])
                : Http::response(['ok' => true, 'result' => true]),
            'http://rust-engine.test:8088/internal/v1/simulate/child/*' => Http::response([
                'ok' => true,
                'mode' => 'sandbox',
                'duration_ms' => 1,
                'calls' => [['method' => 'sendMessage', 'params' => ['text' => 'سلام از Rust'], 'sandbox' => true]],
                'member_state' => ['coins' => 20, 'step' => null, 'current_menu_id' => null],
            ], 200),
        ]);

        $owner = User::query()->create(['name' => 'Maker', 'email' => 'maker@test.com', 'password' => 'secret123']);
        $created = app(MultiBotService::class)->createBot($owner, [
            'name' => 'ربات درختی',
            'template_slug' => 'creator_pro',
            'bot_token' => '777888:AAEEFFGGHHIIJJKKLLMMNNOOPP',
            'is_sandbox' => false,
        ]);
        $bot = $created['bot'];

        // اضافه کردن یک دکمه با قفل چنل اختصاصی و هزینه ۱۵ سکه
        $submenu = $bot->nodes()->where('node_type', 'submenu')->firstOrFail();
        $lockedNode = BotNode::query()->create([
            'bot_id' => $bot->id,
            'parent_id' => $submenu->id,
            'title' => '🔓 محتوای قفل‌دار VIP',
            'node_type' => 'message',
            'display_mode' => 'reply',
            'required_channel' => '@vip_channel',
            'coin_cost' => 15,
            'response_text' => 'محتوای ویژه باز شد!',
        ]);

        // تست کد رونوشت (Blueprint) روی یک ربات خام جدید
        $cloneRes = app(MultiBotService::class)->createBot($owner, ['name' => 'کلون', 'template_slug' => 'blank', 'is_sandbox' => true]);
        $cloneBot = $cloneRes['bot'];
        $this->actingAs($owner)->post("/studio/bots/{$cloneBot->id}/blueprint", [
            'blueprint_input' => $bot->blueprint_code,
        ])->assertRedirect();
        $this->assertTrue($cloneBot->nodes()->where('title', $lockedNode->title)->exists());

        // تست شبیه‌ساز استودیو با موتور Rust
        config(['hajibot.engine.url' => 'http://rust-engine.test:8088']);

        $sim = $this->actingAs($owner)->postJson("/studio/bots/{$bot->id}/simulator/dispatch", [
            'mode' => 'sandbox',
            'dry_run' => true,
            'input_type' => 'text',
            'text' => '/start',
        ])->assertOk();
        $this->assertNotEmpty($sim->json('calls'));
    }

    public function test_economy_referral_wheel_transfer_and_marketplace_bot_purchase(): void
    {
        $seller = User::query()->create(['name' => 'Seller', 'email' => 'seller@test.com', 'password' => 'secret123']);
        $refCode = $seller->ensureReferralCode();

        // ثبت‌نام ایمیلی تاییدنشده بدون پاداش سکه خوش‌آمدگویی یا معرف (جلوگیری از فارم سکه با ایمیل یک‌بارمصرف)
        $this->post('/auth/register', [
            'name' => 'Buyer',
            'email' => 'buyer@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'ref' => $refCode,
        ])->assertRedirect('/studio');

        $buyer = User::query()->where('email', 'buyer@test.com')->firstOrFail();
        $this->assertSame($seller->id, $buyer->referred_by);
        $this->assertSame(50, $seller->fresh()->coins); // no unverified email referral minting
        $this->assertSame(0, $buyer->coins); // unverified email starts with 0 coins

        // انتقال سکه از فروشنده به خریدار و گردونه شانس
        $this->actingAs($seller)->post('/coins/transfer', [
            'target' => $buyer->email,
            'amount' => 20,
        ])->assertRedirect();
        $this->assertSame(30, $seller->fresh()->coins);
        $this->assertSame(20, $buyer->fresh()->coins);

        $wheelRes = $this->actingAs($buyer)->postJson('/coins/wheel')->assertOk();
        $this->assertTrue($wheelRes->json('ok'));

        // ساخت ربات توسط فروشنده و ثبت آگهی فروش برای ۳۰ سکه
        $botRes = app(MultiBotService::class)->createBot($seller, ['name' => 'ربات فروشی', 'template_slug' => 'support_desk', 'is_sandbox' => true]);
        $bot = $botRes['bot'];
        $this->actingAs($seller)->post("/studio/bots/{$bot->id}/sell", [
            'price_coins' => 30,
            'description' => 'ربات آماده پشتیبانی',
        ])->assertRedirect();

        $listing = BotListing::query()->where('bot_id', $bot->id)->firstOrFail();

        // اطمینان از کافی بودن سکه خریدار (برای تست قطعی خرید)
        app(CoinEconomyService::class)->credit($buyer, 100, 'admin_adjust', 'شارژ تست');
        $buyerCoinsBefore = $buyer->fresh()->coins;

        $this->actingAs($buyer)->post("/marketplace/{$listing->id}/buy")->assertRedirect();
        $this->assertSame('sold', $listing->fresh()->status);
        $this->assertSame($buyer->id, $bot->fresh()->owner_id);
        $this->assertSame($buyerCoinsBefore - 30, $buyer->fresh()->coins);
        $this->assertSame(30 + 30, $seller->fresh()->coins);
    }
}
