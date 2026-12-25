<?php

namespace Tests\Feature;

use App\Models\AirdropClaim;
use App\Models\BotListing;
use App\Models\BotMember;
use App\Models\CoinOrder;
use App\Models\User;
use App\Services\ExternalFeedService;
use App\Services\MultiBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExtendedLegacyParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_coin_orders_and_marketplace_deal_types(): void
    {
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@test.com', 'password' => 'secret123']);
        $owner->role = 'owner';
        $owner->save();

        $seller = User::query()->create(['name' => 'Seller', 'email' => 'seller@test.com', 'password' => 'secret123']);
        $buyer = User::query()->create(['name' => 'Buyer', 'email' => 'buyer@test.com', 'password' => 'secret123']);

        $this->actingAs($buyer)->post('/coins/orders', [
            'package' => 'bronze',
            'payment_method' => 'receipt',
            'receipt_code' => 'TRX-998877',
            'note' => 'پرداخت تستی',
        ])->assertRedirect();

        $order = CoinOrder::query()->where('user_id', $buyer->id)->firstOrFail();
        $this->assertSame('pending', $order->status);

        // ادمین عادی بدون نقش owner نباید بتواند سفارش سکه تایید کند، ولی owner تایید می‌کند
        $this->actingAs($buyer)->get('/admin/orders')->assertStatus(403);
        $this->actingAs($owner)->get('/admin/orders')->assertOk();
        $this->actingAs($owner)->post("/admin/orders/{$order->id}/decide", [
            'decision' => 'approve',
        ])->assertRedirect();

        $this->assertSame('approved', $order->fresh()->status);
        $this->assertSame(150, $buyer->fresh()->coins); // 50 + 100

        // تست انواع معامله بازارچه (barter + free)
        $barterBot = app(MultiBotService::class)->createBot($seller, ['name' => 'ربات معاوضه', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];
        $freeBot = app(MultiBotService::class)->createBot($seller, ['name' => 'ربات رایگان', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];

        $this->actingAs($seller)->post("/studio/bots/{$barterBot->id}/sell", [
            'deal_type' => 'barter',
            'description' => 'معاوضه با ربات موزیک',
        ])->assertRedirect();
        $this->actingAs($seller)->post("/studio/bots/{$freeBot->id}/sell", [
            'deal_type' => 'free',
            'description' => 'رایگان برای تست',
        ])->assertRedirect();

        $barterListing = BotListing::query()->where('bot_id', $barterBot->id)->firstOrFail();
        $freeListing = BotListing::query()->where('bot_id', $freeBot->id)->firstOrFail();

        // آگهی معاوضه‌ای خرید آنی با سکه ندارد
        $this->actingAs($buyer)->post("/marketplace/{$barterListing->id}/buy")->assertRedirect();
        $this->assertSame('active', $barterListing->fresh()->status);
        $this->assertSame($seller->id, $barterBot->fresh()->owner_id);

        // آگهی رایگان با ۰ سکه آنی منتقل می‌شود
        $this->actingAs($buyer)->post("/marketplace/{$freeListing->id}/buy")->assertRedirect();
        $this->assertSame('sold', $freeListing->fresh()->status);
        $this->assertSame($buyer->id, $freeBot->fresh()->owner_id);
        $this->assertSame(150, $buyer->fresh()->coins);
    }

    public function test_studio_moderation_kv_rules_and_airdrop_claim_decisions(): void
    {
        $owner = User::query()->create(['name' => 'AirdropOwner', 'email' => 'air@test.com', 'password' => 'secret123']);
        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'ربات ایردراپ و گروهبان',
            'template_slug' => 'airdrop',
            'is_sandbox' => true,
        ])['bot'];

        // تنظیم قفل‌ها و مودریشن گروه در استودیو
        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/moderation", [
            'captcha_enabled' => '1',
            'phone_lock_enabled' => '1',
            'phone_iran_only' => '1',
            'anti_link' => '1',
            'max_warns' => 2,
            'warn_action' => 'mute',
            'group_autodel_seconds' => 30,
        ])->assertRedirect();

        $bot->refresh();
        $this->assertTrue((bool) $bot->setting('captcha_enabled'));
        $this->assertTrue((bool) $bot->setting('anti_link'));
        $this->assertSame(2, (int) $bot->setting('max_warns'));

        // ثبت KV سراسری و قوانین فیلتر/جایگزینی
        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/kv", [
            'scope' => 'global',
            'key' => 'NOTICE',
            'value' => 'واریزها امشب انجام می‌شود',
        ])->assertRedirect();

        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/rules", [
            'rule_type' => 'replace',
            'pattern' => 'TRX',
            'replacement' => 'ترون',
        ])->assertRedirect();

        // رد درخواست برداشت توسط مالک -> عودت ۸۰ سکه به عضو
        $member = BotMember::query()->create([
            'bot_id' => $bot->id,
            'user_telegram_id' => 9200,
            'name' => 'Miner',
            'wallet_address' => 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb',
            'coins' => 40,
        ]);
        $claim = AirdropClaim::query()->create([
            'bot_id' => $bot->id,
            'bot_member_id' => $member->id,
            'wallet_address' => 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb',
            'amount' => 80,
            'status' => 'pending',
        ]);

        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/claims/{$claim->id}", [
            'decision' => 'rejected',
        ])->assertRedirect();
        $this->assertSame(120, $member->fresh()->coins);
        $this->assertSame('rejected', $claim->fresh()->status);
    }

    public function test_rss_api_ssrf_block_channel_search_png_generators_and_tools_page(): void
    {
        Http::fake([
            'https://example.com/feed.xml' => Http::response('<rss><channel><item><title>خبر اول حاجی</title><link>https://example.com/1</link></item></channel></rss>', 200),
            'https://example.com/quote.json' => Http::response(['message' => 'پاسخ وب‌سرویس تست'], 200),
            'https://t.me/s/mytestchan*' => Http::response(
                '<div class="tgme_widget_message_text">سلام ربات‌ساز حاجی</div><a class="tgme_widget_message_date" href="https://t.me/mytestchan/42"><time datetime="2026-12-01T12:00:00+00:00">dec</time></a>',
                200
            ),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]]),
        ]);

        /** @var ExternalFeedService $feeds */
        $feeds = app(ExternalFeedService::class);
        $this->assertFalse($feeds->isSafePublicUrl('http://127.0.0.1/admin'));
        $this->assertFalse($feeds->isSafePublicUrl('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse($feeds->validateMeliCode('0011223344')['valid']);
        $this->assertTrue($feeds->validateMeliCode('0499370899')['valid']);
        $this->assertNotEmpty($feeds->stylizeFont('Haji'));
        $this->assertSame('خوبی', $feeds->finglishToPersian('khobi'));

        // تست تصویر کپچا و نمودار PNG خالص
        $captchaRes = $this->get('/tools/captcha.png?cap=AB78&style=2')->assertOk();
        $this->assertSame('image/png', $captchaRes->headers->get('Content-Type'));
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", (string) $captchaRes->getContent());

        $chartRes = $this->get('/tools/chart.png?dayamar[Sat]=10&dayamar[Sun]=35')->assertOk();
        $this->assertSame('image/png', $chartRes->headers->get('Content-Type'));
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", (string) $chartRes->getContent());

        // تست وب‌سرویس جستجوی کانال در هر دو حالت JSON و XML + صفحه ابزارها
        $this->getJson('/tools/channel-search?username=mytestchan&search=حاجی&type=json')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result.0.message_id', '42');

        $xmlRes = $this->get('/tools/channel-search?username=mytestchan&search=حاجی&type=xml')->assertOk();
        $this->assertStringContainsString('<rootTag>', (string) $xmlRes->getContent());
        $this->assertStringContainsString('<message_id>42</message_id>', (string) $xmlRes->getContent());

        $this->get('/tools?meli=0499370899&font_text=Haji')->assertOk();

        // رد لینک لوکال در استودیو و پذیرش لینک امن RSS
        $owner = User::query()->create(['name' => 'ToolsMaker', 'email' => 'tm@test.com', 'password' => 'secret123']);
        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'ربات ابزارها',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];

        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/nodes", [
            'title' => 'SSRF Test',
            'node_type' => 'rss',
            'display_mode' => 'reply',
            'url' => 'http://127.0.0.1/feed.xml',
        ])->assertSessionHasErrors('url');

        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/nodes", [
            'title' => '📰 اخبار RSS',
            'node_type' => 'rss',
            'display_mode' => 'reply',
            'url' => 'https://example.com/feed.xml',
        ])->assertRedirect();

        $this->actingAs($owner)->post("/studio/bots/{$bot->id}/nodes", [
            'title' => '📊 نمودار ربات',
            'node_type' => 'chart',
            'display_mode' => 'reply',
        ])->assertRedirect();
    }
}
