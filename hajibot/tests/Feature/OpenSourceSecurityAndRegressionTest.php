<?php

namespace Tests\Feature;

use App\Models\AdBanner;
use App\Models\AirdropClaim;
use App\Models\BotBroadcast;
use App\Models\BotFlow;
use App\Models\BotListing;
use App\Models\BotMember;
use App\Models\BotNode;
use App\Models\CoinOrder;
use App\Models\DailyStat;
use App\Models\LockChannel;
use App\Models\MediaBundle;
use App\Models\ScheduledDeletion;
use App\Models\User;
use App\Services\AiResponderService;
use App\Services\AuthTokenService;
use App\Services\CoinEconomyService;
use App\Services\ExternalFeedService;
use App\Services\JalaliDate;
use App\Services\MediaDeliveryService;
use App\Services\MediaManagementService;
use App\Services\MultiBotService;
use App\Services\PaymentGatewayService;
use App\Services\StatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenSourceSecurityAndRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_child_bot_cascades_locks_scheduled_deletions_and_bundles_without_leaking_to_master(): void
    {
        $owner = User::query()->create(['name' => 'Maker', 'email' => 'maker@example.com', 'password' => 'secret123']);
        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'Child Cascade Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];

        $childLock = LockChannel::query()->create([
            'bot_id' => $bot->id,
            'channel_identifier' => '@child_only_lock',
            'kind' => 'public',
            'is_active' => true,
        ]);
        $masterLock = LockChannel::query()->create([
            'bot_id' => null,
            'channel_identifier' => '@master_lock',
            'kind' => 'public',
            'is_active' => true,
        ]);
        $childDeletion = ScheduledDeletion::query()->create([
            'bot_id' => $bot->id,
            'chat_id' => 111222,
            'message_id' => 55,
            'action' => 'delete',
            'due_at' => now()->addMinute(),
        ]);
        $childBundle = MediaBundle::query()->forceCreate([
            'code' => 'CHLD01',
            'bot_id' => $bot->id,
            'uploader_id' => $owner->id,
            'title' => 'Child Private File',
            'is_public' => true,
            'is_active' => true,
        ]);

        // Public catalog scope must never leak child-bot bundles
        $this->assertFalse(MediaBundle::query()->publiclyVisible()->where('id', $childBundle->id)->exists());

        $bot->delete();

        $this->assertDatabaseMissing('lock_channels', ['id' => $childLock->id]);
        $this->assertDatabaseMissing('scheduled_deletions', ['id' => $childDeletion->id]);
        $this->assertDatabaseMissing('media_bundles', ['id' => $childBundle->id]);
        // Master lock stays untouched and no orphaned bot_id = null lock was created
        $this->assertDatabaseHas('lock_channels', ['id' => $masterLock->id, 'bot_id' => null]);
        $this->assertSame(1, LockChannel::query()->whereNull('bot_id')->count());
    }

    public function test_payment_gateway_forbids_sandbox_in_production_and_staging_and_never_falls_back_silently(): void
    {
        $user = User::query()->create(['name' => 'Buyer', 'email' => 'buyer@example.com', 'password' => 'secret123']);
        $gateway = app(PaymentGatewayService::class);

        $origEnv = $this->app['env'];
        try {
            foreach (['production', 'staging'] as $protectedEnv) {
                $this->app['env'] = $protectedEnv;

                // Explicit sandbox driver is blocked in BOTH production and staging (using REAL `hajibot.gateway.*` keys!)
                config()->set('hajibot.gateway.driver', 'sandbox');
                $this->assertSame('disabled', $gateway->activeDriver(), "sandbox must be blocked in {$protectedEnv}");

                // Zarinpal without merchant_id must NOT silently fall back to sandbox
                config()->set('hajibot.gateway.driver', 'zarinpal');
                config()->set('hajibot.gateway.zarinpal_merchant_id', '');
                $this->assertSame('disabled', $gateway->activeDriver(), "zarinpal without merchant_id must stay disabled in {$protectedEnv}");

                // Zarinpal with merchant_id is active and uses live endpoint when zarinpal_sandbox=false
                config()->set('hajibot.gateway.zarinpal_merchant_id', '00000000-0000-0000-0000-000000000001');
                config()->set('hajibot.gateway.zarinpal_sandbox', false);
                $this->assertSame('zarinpal', $gateway->activeDriver());

                $order = CoinOrder::query()->create([
                    'user_id' => $user->id,
                    'package_name' => 'تست',
                    'coins_amount' => 100,
                    'price_toman' => 20000,
                    'payment_method' => 'gateway',
                    'gateway' => 'sandbox',
                    'authority' => 'SBX-BLOCKED-'.strtoupper($protectedEnv),
                    'status' => 'pending',
                ]);

                $this->actingAs($user)
                    ->get(route('coins.gateway.sandbox', $order->authority))
                    ->assertNotFound();

                $this->actingAs($user)
                    ->withSession(['_token' => 'test-csrf-token'])
                    ->post(route('coins.gateway.sandbox.submit', $order->authority), [
                        '_token' => 'test-csrf-token',
                        'action' => 'ok',
                    ])
                    ->assertNotFound();
            }
        } finally {
            $this->app['env'] = $origEnv;
        }
    }

    public function test_lucky_wheel_expected_value_is_negative_and_daily_spin_cap_is_enforced(): void
    {
        $totalWeight = array_sum(array_column(CoinEconomyService::WHEEL_PRIZES, 'weight'));
        $expectedPayout = 0.0;
        foreach (CoinEconomyService::WHEEL_PRIZES as $prize) {
            $expectedPayout += $prize['reward'] * ($prize['weight'] / $totalWeight);
        }
        $this->assertSame(100, $totalWeight);
        $this->assertLessThan(CoinEconomyService::WHEEL_COST, $expectedPayout);

        $user = User::query()->create([
            'name' => 'Spinner',
            'email' => 'spin@example.com',
            'password' => 'secret123',
        ]);
        $user->coins = 5000;
        $user->save();

        $economy = app(CoinEconomyService::class);
        for ($i = 0; $i < CoinEconomyService::MAX_DAILY_SPINS; $i++) {
            $res = $economy->spinWheel($user->fresh());
            $this->assertTrue($res['ok'], "Spin #{$i} should succeed");
        }

        $capped = $economy->spinWheel($user->fresh());
        $this->assertFalse($capped['ok']);
        $this->assertStringContainsString('سقف روزانه', $capped['message']);
    }

    public function test_blueprint_strips_ai_key_blocks_ssrf_and_enforces_share_opt_in(): void
    {
        $alice = User::query()->create(['name' => 'Alice', 'email' => 'alice@example.com', 'password' => 'secret123']);
        $bob = User::query()->create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'secret123']);

        $multiBot = app(MultiBotService::class);
        $ai = app(AiResponderService::class);

        $aliceBot = $multiBot->createBot($alice, [
            'name' => 'Alice Private Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];
        $aliceBot->settings = [
            'ai_api_key_enc' => $ai->encryptKey('AIza-SUPER-SECRET-TEST-KEY'),
            'captcha_enabled' => true,
            'allow_blueprint_share' => false,
        ];
        $aliceBot->save();

        // Export must strip ai_api_key_enc while keeping safe allowlisted settings
        $exported = $multiBot->exportBlueprint($aliceBot);
        $this->assertArrayNotHasKey('ai_api_key_enc', $exported['settings'] ?? []);
        $this->assertTrue($exported['settings']['captcha_enabled'] ?? false);

        $bobBot = $multiBot->createBot($bob, [
            'name' => 'Bob Target Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];

        // Bob cannot import Alice's private blueprint code without allow_blueprint_share
        $this->actingAs($bob)
            ->post(route('studio.bots.blueprint.import', $bobBot), [
                'blueprint_input' => $aliceBot->blueprint_code,
            ])
            ->assertSessionHasErrors('blueprint_input');

        // Once Alice enables allow_blueprint_share, Bob can import it
        $aliceBot->settings = array_merge($aliceBot->settings ?? [], ['allow_blueprint_share' => true]);
        $aliceBot->save();
        $this->actingAs($bob)
            ->post(route('studio.bots.blueprint.import', $bobBot), [
                'blueprint_input' => $aliceBot->blueprint_code,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        // Blueprint JSON import must neutralize SSRF private URLs on rss/api nodes (set url = null)
        $maliciousBlueprint = [
            'nodes' => [
                ['ref_id' => 1, 'title' => 'Safe Msg', 'node_type' => 'message', 'display_mode' => 'reply', 'response_text' => 'ok'],
                ['ref_id' => 2, 'title' => 'SSRF RSS', 'node_type' => 'rss', 'display_mode' => 'reply', 'url' => 'http://127.0.0.1/secret.xml'],
                ['ref_id' => 3, 'title' => 'SSRF API', 'node_type' => 'api', 'display_mode' => 'reply', 'url' => 'http://169.254.169.254/latest/meta-data/'],
            ],
        ];
        $importedCount = $multiBot->importBlueprint($bobBot, $maliciousBlueprint);
        $this->assertSame(3, $importedCount);
        $this->assertNull($bobBot->nodes()->where('title', 'SSRF RSS')->firstOrFail()->url);
        $this->assertNull($bobBot->nodes()->where('title', 'SSRF API')->firstOrFail()->url);
    }

    public function test_studio_node_creation_blocks_cross_user_private_bundle_idor(): void
    {
        $victim = User::query()->create(['name' => 'Victim', 'email' => 'victim@example.com', 'password' => 'secret123']);
        $attacker = User::query()->create(['name' => 'Attacker', 'email' => 'attacker@example.com', 'password' => 'secret123']);

        $victimPrivateBundle = MediaBundle::query()->forceCreate([
            'code' => 'PRIV99',
            'uploader_id' => $victim->id,
            'title' => 'Victim Confidential File',
            'is_public' => false,
            'is_active' => true,
        ]);

        $attackerBot = app(MultiBotService::class)->createBot($attacker, [
            'name' => 'Attacker Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];

        $this->actingAs($attacker)
            ->post(route('studio.bots.nodes.store', $attackerBot), [
                'title' => 'Steal File',
                'node_type' => 'bundle',
                'display_mode' => 'reply',
                'bundle_id' => $victimPrivateBundle->id,
            ])
            ->assertSessionHasErrors('bundle_id');
    }

    public function test_hajibot_admin_ids_grants_admin_not_owner_and_blocks_owner_routes(): void
    {
        config()->set('hajibot.bot.owner_id', 100001);
        config()->set('hajibot.bot.admin_ids', [200002]);

        $staff = User::query()->create([
            'name' => 'Staff Admin',
            'email' => 'staff@example.com',
            'password' => 'secret123',
            'telegram_id' => 200002,
        ]);

        $this->assertTrue($staff->isAdmin());
        $this->assertFalse($staff->isOwner());
        $this->assertTrue($staff->hasPermission('media'));
        $this->assertFalse($staff->hasPermission('admins'));
        $this->assertFalse($staff->hasPermission('bot_power'));

        // Staff admin cannot invoke owner-only webhook endpoint
        $this->actingAs($staff)
            ->post(route('admin.settings.webhook'), ['action' => 'delete'])
            ->assertForbidden();
    }

    public function test_unchecking_checkboxes_persists_false_across_studio_and_admin(): void
    {
        $owner = User::query()->create(['name' => 'RootOwner', 'email' => 'root@example.com', 'password' => 'secret123']);
        $owner->role = 'owner';
        $owner->save();

        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'Checkbox Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];
        $bot->is_active = true;
        $bot->settings = ['word_filter_enabled' => true, 'allow_blueprint_share' => true];
        $bot->save();

        // Uncheck is_active & allow_blueprint_share
        $this->actingAs($owner)
            ->put(route('studio.bots.update', $bot), [
                'name' => 'Checkbox Bot',
                'is_active' => '0',
                'allow_blueprint_share' => '0',
            ])
            ->assertRedirect();
        $bot->refresh();
        $this->assertFalse($bot->is_active);
        $this->assertFalse((bool) $bot->setting('allow_blueprint_share', true));

        // Uncheck word_filter_enabled in moderation
        $this->actingAs($owner)
            ->post(route('studio.bots.moderation', $bot), [
                'word_filter_enabled' => '0',
                'captcha_style' => '2',
            ])
            ->assertRedirect();
        $bot->refresh();
        $this->assertFalse((bool) $bot->setting('word_filter_enabled', true));
        $this->assertSame('2', $bot->setting('captcha_style'));

        // Uncheck is_public & is_active on MediaBundle edit
        $bundle = MediaBundle::query()->forceCreate([
            'code' => 'CHKBX1',
            'uploader_id' => $owner->id,
            'title' => 'Toggle Bundle',
            'is_public' => true,
            'is_active' => true,
        ]);
        $this->actingAs($owner)
            ->put(route('admin.bundles.update', $bundle), [
                'title' => 'Toggle Bundle',
                'max_downloads' => 0,
                'is_public' => '0',
                'is_active' => '0',
            ])
            ->assertRedirect();
        $bundle->refresh();
        $this->assertFalse($bundle->is_public);
        $this->assertFalse($bundle->is_active);

        // Uncheck show_in_main_menu, show_in_bot_commands, is_active on BotFlow
        $flow = BotFlow::query()->create([
            'name' => 'Test Flow',
            'trigger_type' => 'command',
            'trigger_value' => 'mycmd',
            'response_text' => 'hello',
            'show_in_main_menu' => true,
            'show_in_bot_commands' => true,
            'is_active' => true,
        ]);
        $this->actingAs($owner)
            ->put(route('admin.builder.flows.update', $flow), [
                'name' => 'Test Flow',
                'trigger_type' => 'command',
                'trigger_value' => 'mycmd',
                'response_text' => 'hello',
                'show_in_main_menu' => '0',
                'show_in_bot_commands' => '0',
                'is_active' => '0',
            ])
            ->assertRedirect();
        $flow->refresh();
        $this->assertFalse($flow->show_in_main_menu);
        $this->assertFalse($flow->show_in_bot_commands);
        $this->assertFalse($flow->is_active);
    }

    public function test_simulator_views_escape_script_and_quote_payloads_safely(): void
    {
        $owner = User::query()->create(['name' => 'SimOwner', 'email' => 'simowner@example.com', 'password' => 'secret123']);
        $owner->role = 'owner';
        $owner->save();

        $xssPayload = "');alert(1);//<script>alert(2)</script>";

        BotFlow::query()->create([
            'name' => $xssPayload,
            'trigger_type' => 'command',
            'trigger_value' => 'safe_cmd',
            'response_text' => 'ok',
            'show_in_main_menu' => true,
            'is_active' => true,
        ]);

        $adminSimHtml = (string) $this->actingAs($owner)
            ->get(route('admin.simulator.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('<script>alert(2)</script>', $adminSimHtml);
        $this->assertStringNotContainsString("sendText('{$xssPayload}')", $adminSimHtml);

        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'XSS Test Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];
        BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => $xssPayload,
            'node_type' => 'message',
            'display_mode' => 'reply',
            'response_text' => 'hi',
            'is_active' => true,
        ]);

        $studioSimHtml = (string) $this->actingAs($owner)
            ->get(route('studio.bots.simulator', $bot))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('<script>alert(2)</script>', $studioSimHtml);
        $this->assertStringNotContainsString("sendText('{$xssPayload}')", $studioSimHtml);
    }

    public function test_ad_banner_rejects_javascript_scheme_in_validation_and_accessor(): void
    {
        $owner = User::query()->create(['name' => 'AdOwner', 'email' => 'adowner@example.com', 'password' => 'secret123']);
        $owner->role = 'owner';
        $owner->save();

        $this->actingAs($owner)
            ->post(route('admin.ads.store'), [
                'kind' => 'text',
                'title' => 'Bad Ad',
                'text' => 'Click me',
                'target_url' => 'javascript:alert(1)',
                'position' => 'back',
            ])
            ->assertSessionHasErrors('target_url');

        $legacyBad = AdBanner::query()->create([
            'kind' => 'text',
            'title' => 'Legacy Bad',
            'text' => 'Old row',
            'target_url' => 'javascript:alert(9)',
            'position' => 'back',
            'is_active' => true,
        ]);
        $this->assertNull($legacyBad->safeTargetUrl());

        $safeAd = AdBanner::query()->create([
            'kind' => 'text',
            'title' => 'Safe Ad',
            'text' => 'Good row',
            'target_url' => 'https://example.com/promo',
            'position' => 'back',
            'is_active' => true,
        ]);
        $this->assertSame('https://example.com/promo', $safeAd->safeTargetUrl());
    }

    public function test_studio_broadcast_status_json_enforces_ownership_and_zero_target_completes(): void
    {
        $owner = User::query()->create(['name' => 'BcOwner', 'email' => 'bcowner@example.com', 'password' => 'secret123']);
        $stranger = User::query()->create(['name' => 'Stranger', 'email' => 'stranger@example.com', 'password' => 'secret123']);

        $bot = app(MultiBotService::class)->createBot($owner, [
            'name' => 'Broadcast Status Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];
        $bot->is_sandbox = false;
        $bot->bot_token = '123456:TEST_TOKEN_FOR_BROADCAST_UNIT';
        $bot->save();

        // Zero-target live broadcast completes immediately
        $this->actingAs($owner)
            ->post(route('studio.bots.broadcasts.store', $bot), [
                'audience' => 'all',
                'message_text' => 'Hello empty audience',
            ])
            ->assertRedirect();

        /** @var BotBroadcast $broadcast */
        $broadcast = $bot->broadcasts()->latest('id')->firstOrFail();
        $this->assertSame('completed', $broadcast->status);

        // Owner receives live status JSON
        $this->actingAs($owner)
            ->getJson(route('studio.bots.broadcasts.status', [$bot, $broadcast]))
            ->assertOk()
            ->assertJsonPath('id', $broadcast->id)
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('total_targets', 0)
            ->assertJsonPath('percent', 100);

        // Non-owner is forbidden
        $this->actingAs($stranger)
            ->getJson(route('studio.bots.broadcasts.status', [$bot, $broadcast]))
            ->assertForbidden();
    }

    public function test_channel_search_scopes_posts_by_message_wrap_container(): void
    {
        $html = <<<'HTML'
<div class="tgme_widget_message_wrap">
    <a class="tgme_widget_message_date" href="https://t.me/samplech/101"><time datetime="2026-12-01T10:00:00+00:00">10:00</time></a>
</div>
<div class="tgme_widget_message_wrap">
    <div class="tgme_widget_message_text">متن واقعی پست دوم</div>
    <a class="tgme_widget_message_date" href="https://t.me/samplech/102"><time datetime="2026-12-01T11:00:00+00:00">11:00</time></a>
</div>
HTML;

        Http::fake([
            'https://t.me/s/samplech*' => Http::response($html, 200),
        ]);

        $res = app(ExternalFeedService::class)->searchTelegramChannel('@samplech', 'پست');
        $this->assertTrue($res['ok']);
        $this->assertSame(2, $res['count']);
        // Latest post first (102 has text, 101 photo-only has empty excerpt — NOT misaligned!)
        $this->assertSame('102', $res['results'][0]['message_id']);
        $this->assertSame('متن واقعی پست دوم', $res['results'][0]['excerpt']);
        $this->assertSame('101', $res['results'][1]['message_id']);
        $this->assertSame('', $res['results'][1]['excerpt']);
    }

    public function test_utc_db_alignment_allows_rust_issued_otp_and_tehran_jalali_display(): void
    {
        $this->assertSame('UTC', config('app.timezone'));

        $tgUser = app(AuthTokenService::class)->findOrCreateTelegramUser(515151, 'UtcUser', 'utcuser');
        $code = 'A1B2C3D4';
        // Simulate Rust HajiEngine writing a UTC timestamp directly into `web_login_tokens` (now + 10 min UTC)
        DB::table('web_login_tokens')->insert([
            'user_id' => $tgUser->id,
            'telegram_id' => 515151,
            'token_hash' => hash('sha256', $code),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $consumed = app(AuthTokenService::class)->consumeOtp($code);
        $this->assertNotNull($consumed, 'Rust UTC OTP must be accepted by Laravel without 3.5h timezone drift');
        $this->assertSame($tgUser->id, $consumed->id);

        // Jalali date formatting still converts UTC instants to Asia/Tehran (+03:30)
        $jalali = app(JalaliDate::class);
        $utcMidnight = Carbon::create(2026, 3, 21, 0, 0, 0, 'UTC');
        $this->assertSame('1405/01/01 03:30', $jalali->formatDateTime($utcMidnight));
        // Jalali validation rejects invalid month days and non-leap Esfand 30
        $this->assertNull($jalali->jalaliToGregorianString('1403/07/31'));
        $this->assertNull($jalali->jalaliToGregorianString('1404/12/30'));
        $this->assertSame('2025-03-20', $jalali->jalaliToGregorianString('1403/12/30'));
    }

    public function test_child_bot_default_wheel_cost_and_blueprint_sanitization(): void
    {
        $owner = User::query()->create(['name' => 'WheelOwner', 'email' => 'wheel@example.com', 'password' => 'secret123']);
        $multiBot = app(MultiBotService::class);
        $bot = $multiBot->createBot($owner, [
            'name' => 'Safe Wheel Bot',
            'template_slug' => 'blank',
            'is_sandbox' => true,
        ])['bot'];

        // Default child-bot wheel cost must be >= 15 (strictly above 13.10 EV)
        $this->assertGreaterThanOrEqual(15, (int) $bot->setting('wheel_cost'));

        // Blueprint import must clamp wheel_cost >= 15, block negative/huge values, and strip SSRF payload_json.url
        $multiBot->importBlueprint($bot, [
            'settings' => [
                'wheel_cost' => 1,
                'coin_welcome' => -500,
                'coin_referral' => 9999999,
                'max_warns' => ['evil' => 'array'],
                'warn_action' => 'drop_table',
            ],
            'nodes' => [
                [
                    'ref_id' => 1,
                    'title' => 'SSRF Payload Node',
                    'node_type' => 'api',
                    'display_mode' => 'reply',
                    'payload_json' => [
                        'url' => 'http://100.64.0.10/internal',
                        'delta' => 999999,
                    ],
                ],
            ],
        ]);

        $bot->refresh();
        $this->assertSame(15, (int) $bot->setting('wheel_cost'));
        $this->assertSame(0, (int) $bot->setting('coin_welcome'));
        $this->assertSame(10000, (int) $bot->setting('coin_referral'));
        $this->assertSame('mute', $bot->setting('warn_action'));

        $node = $bot->nodes()->where('title', 'SSRF Payload Node')->firstOrFail();
        $this->assertArrayNotHasKey('url', $node->payload_json ?? []);
        $this->assertSame(10000, $node->payload_json['delta'] ?? null);
    }

    public function test_rust_engine_client_coalesces_bulk_writes_and_cleans_state_on_rollback(): void
    {
        config([
            'hajibot.engine.url' => 'http://rust-engine.test:8088',
            'hajibot.engine.notify_in_tests' => true,
        ]);

        $sent = [];
        Http::fake([
            'http://rust-engine.test:8088/internal/v1/cache/invalidate' => function (ClientRequest $r) use (&$sent) {
                $sent[] = $r->data();

                return Http::response(['ok' => true], 200);
            },
        ]);

        $owner = User::query()->create(['name' => 'TxOwner', 'email' => 'tx@example.com', 'password' => 'secret123']);
        $bot1 = app(MultiBotService::class)->createBot($owner, ['name' => 'Bot1', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];
        $bot2 = app(MultiBotService::class)->createBot($owner, ['name' => 'Bot2', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];
        $sent = [];

        // 1. Rolled-back transaction must send 0 invalidations AND clear pending keys
        try {
            DB::transaction(function () use ($bot1): void {
                BotNode::query()->create([
                    'bot_id' => $bot1->id,
                    'title' => 'Will Rollback',
                    'node_type' => 'message',
                    'display_mode' => 'reply',
                ]);
                throw new \RuntimeException('simulated rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertCount(0, $sent, 'rolled-back tx must not invalidate Rust cache');

        // 2. Subsequent committed transaction with 5 writes to bot2 must coalesce into 1 call for bot2 ONLY (no bot1 leak!)
        DB::transaction(function () use ($bot2): void {
            for ($i = 1; $i <= 5; $i++) {
                BotNode::query()->create([
                    'bot_id' => $bot2->id,
                    'title' => "Bulk Node {$i}",
                    'node_type' => 'message',
                    'display_mode' => 'reply',
                ]);
            }
        });

        $this->assertCount(1, $sent, '5 writes in one tx must coalesce into exactly 1 cache invalidation');
        $this->assertSame($bot2->id, (int) ($sent[0]['bot_id'] ?? 0));

        // 3. Sibling nested transactions at the same depth: Inner #1 commits bot1, sibling Inner #2 rolls back bot2 -> ONLY bot1 invalidates!
        $sent = [];
        DB::transaction(function () use ($bot1, $bot2): void {
            DB::transaction(function () use ($bot1): void {
                BotNode::query()->create([
                    'bot_id' => $bot1->id,
                    'title' => 'Committed Sibling',
                    'node_type' => 'message',
                    'display_mode' => 'reply',
                ]);
            });

            try {
                DB::transaction(function () use ($bot2): void {
                    BotNode::query()->create([
                        'bot_id' => $bot2->id,
                        'title' => 'Rolled Back Sibling',
                        'node_type' => 'message',
                        'display_mode' => 'reply',
                    ]);
                    throw new \RuntimeException('rollback sibling inner tx');
                });
            } catch (\RuntimeException) {
            }
        });

        $this->assertCount(1, $sent, 'rolled-back sibling nested tx must NOT leak its bot_id invalidation');
        $this->assertSame($bot1->id, (int) ($sent[0]['bot_id'] ?? 0));
    }

    public function test_ownership_transfer_and_purchase_demote_seller_pause_other_listings_and_reject_non_bot(): void
    {
        $seller = User::query()->create(['name' => 'Seller', 'email' => 'sell2@example.com', 'password' => 'secret123']);
        $buyer = User::query()->create(['name' => 'Buyer', 'email' => 'buy2@example.com', 'password' => 'secret123']);
        $buyer->coins = 200;
        $buyer->save();

        $multiBot = app(MultiBotService::class);
        $bot = $multiBot->createBot($seller, ['name' => 'SaleBot', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];

        $sellerMember = BotMember::query()->create([
            'bot_id' => $bot->id,
            'user_telegram_id' => 444555,
            'name' => 'SellerInBot',
            'role' => 'owner',
        ]);

        // Two active listings for the same bot
        $listing1 = BotListing::query()->create([
            'seller_id' => $seller->id,
            'bot_id' => $bot->id,
            'listing_type' => 'bot',
            'title' => 'Listing 1',
            'deal_type' => 'coins',
            'price_coins' => 50,
            'status' => 'active',
        ]);
        $listing2 = BotListing::query()->create([
            'seller_id' => $seller->id,
            'bot_id' => $bot->id,
            'listing_type' => 'bot',
            'title' => 'Listing 2 Duplicate',
            'deal_type' => 'coins',
            'price_coins' => 60,
            'status' => 'active',
        ]);
        // Non-bot listing must be rejected without debiting buyer
        $bundleListing = BotListing::query()->create([
            'seller_id' => $seller->id,
            'listing_type' => 'bundle',
            'title' => 'Bundle Listing',
            'deal_type' => 'coins',
            'price_coins' => 30,
            'status' => 'active',
        ]);

        $badRes = $multiBot->purchaseListing($bundleListing, $buyer);
        $this->assertFalse($badRes['ok']);
        $this->assertSame(200, $buyer->fresh()->coins);

        $okRes = $multiBot->purchaseListing($listing1, $buyer);
        $this->assertTrue($okRes['ok']);
        $this->assertSame('member', $sellerMember->fresh()->role, 'former owner bot_member must be demoted');
        $this->assertSame('paused', $listing2->fresh()->status, 'other active listings for sold bot must be paused');
    }

    public function test_ssrf_blocks_cgnat_and_stats_isolate_master_and_7_day_window(): void
    {
        $feeds = app(ExternalFeedService::class);
        $this->assertFalse($feeds->isSafePublicUrl('http://100.64.0.1/metadata'));
        $this->assertFalse($feeds->isSafePublicUrl('http://100.127.255.254/internal'));
        $this->assertFalse($feeds->isSafePublicUrl('http://198.18.0.1/bench'));
        $this->assertFalse($feeds->isSafePublicUrl('http://[::ffff:100.64.0.1]/cgnat6'));
        $this->assertFalse($feeds->isSafePublicUrl('http://[64:ff9b::8.8.8.8]/nat64'));
        $this->assertFalse($feeds->isSafePublicUrl('http://[::ffff:0:127.0.0.1]/v4trans'));

        // LockChannel::normalizedTelegramId preserves basic negative group IDs (matching Rust)
        $basicGroup = new LockChannel(['channel_identifier' => '-123456']);
        $superGroup = new LockChannel(['channel_identifier' => '123456']);
        $this->assertSame('-123456', $basicGroup->normalizedTelegramId());
        $this->assertSame('-100123456', $superGroup->normalizedTelegramId());

        // Seed 10 daily_stats rows: newest 7 have 2 new_users each (=14), older 3 have 100 each (=300)
        for ($d = 1; $d <= 10; $d++) {
            DailyStat::query()->create([
                'date_jalali' => sprintf('1405/01/%02d', $d),
                'date_gregorian' => sprintf('2026-03-%02d', 10 + $d),
                'total_users' => $d * 10,
                'new_users' => $d >= 4 ? 2 : 100,
                'total_downloads' => 0,
                'unique_downloads' => 0,
            ]);
        }

        // Seed 1 Master bundle and 1 Child bundle
        $owner = User::query()->create(['name' => 'StatOwner', 'email' => 'stat@example.com', 'password' => 'secret123']);
        $bot = app(MultiBotService::class)->createBot($owner, ['name' => 'ChildStatBot', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];
        MediaBundle::query()->forceCreate(['code' => 'MSTR01', 'downloads_count' => 11, 'is_active' => true, 'bot_id' => null]);
        MediaBundle::query()->forceCreate(['code' => 'CHLD99', 'downloads_count' => 999, 'is_active' => true, 'bot_id' => $bot->id]);

        $summary = app(StatsService::class)->summary();
        $this->assertSame(14, $summary['week_new_users'], 'week_new_users must sum ONLY latest 7 rows');
        $this->assertSame(1, $summary['bundles_total'], 'Master stats must exclude child-bot bundles');
        $this->assertSame(11, $summary['downloads_total'], 'Master downloads must exclude child-bot downloads');

        $csv = app(MediaManagementService::class)->csvExport();
        $this->assertStringContainsString('MSTR01', $csv);
        $this->assertStringNotContainsString('CHLD99', $csv);

        // PG-safe insertOrIgnore for duplicate downloads & reactions
        $masterBundle = MediaBundle::query()->where('code', 'MSTR01')->firstOrFail();
        $delivery = app(MediaDeliveryService::class);
        $this->assertTrue($delivery->recordDownloadAtomic($masterBundle, $owner, 'hash1', 'web'));
        $this->assertTrue($delivery->recordDownloadAtomic($masterBundle, $owner, 'hash1', 'web'));
        $this->assertIsArray($delivery->react($masterBundle, $owner, true));
        $this->assertSame('duplicate', $delivery->react($masterBundle, $owner, false));
    }

    public function test_admin_rbac_simulator_leave_and_studio_bundle_alignment(): void
    {
        $owner = User::query()->forceCreate(['name' => 'SuperOwner', 'email' => 'so@example.com', 'password' => 'secret123', 'role' => 'owner', 'telegram_id' => 10101]);
        $subAdmin = User::query()->forceCreate([
            'name' => 'SubAdmin',
            'email' => 'sub@example.com',
            'password' => 'secret123',
            'role' => 'admin',
            'permissions' => ['settings', 'users'],
        ]);

        $bot = app(MultiBotService::class)->createBot($owner, ['name' => 'OwnedBot', 'template_slug' => 'blank', 'is_sandbox' => true])['bot'];
        $member = BotMember::query()->create(['bot_id' => $bot->id, 'user_telegram_id' => 7788, 'name' => 'M']);
        $claim = AirdropClaim::query()->create([
            'bot_id' => $bot->id,
            'bot_member_id' => $member->id,
            'wallet_address' => 'TRX12345678',
            'amount' => 50,
            'status' => 'pending',
        ]);

        // Non-owner sub-admin forbidden from deleting users' bots, deciding airdrop claims, or running maintenance
        $this->actingAs($subAdmin)->delete(route('admin.bots.destroy', $bot))->assertForbidden();
        $this->actingAs($subAdmin)->post(route('admin.orders.claims.decide', $claim), ['decision' => 'paid'])->assertForbidden();
        $this->actingAs($subAdmin)->post(route('admin.settings.maintenance'), ['task' => 'stats'])->assertForbidden();

        // Admin bots table must not render Studio/Simulator links for another owner's bot to a non-owner sub-admin
        $this->actingAs($subAdmin)
            ->get(route('admin.bots.index'))
            ->assertOk()
            ->assertDontSee(route('studio.bots.show', $bot));

        // Studio node bundle_id strictly requires bundle belonging to that bot
        $masterPublicBundle = MediaBundle::query()->forceCreate([
            'code' => 'MSTRPUB',
            'is_public' => true,
            'is_active' => true,
            'bot_id' => null,
        ]);
        $childOwnBundle = MediaBundle::query()->forceCreate([
            'code' => 'BOTOWN1',
            'is_public' => false,
            'is_active' => true,
            'bot_id' => $bot->id,
        ]);
        $this->actingAs($owner)
            ->post(route('studio.bots.nodes.store', $bot), [
                'title' => 'Master Ref',
                'node_type' => 'bundle',
                'display_mode' => 'reply',
                'bundle_id' => $masterPublicBundle->id,
            ])
            ->assertSessionHasErrors('bundle_id');
        $this->actingAs($owner)
            ->post(route('studio.bots.nodes.store', $bot), [
                'title' => 'Bot Own File',
                'node_type' => 'bundle',
                'display_mode' => 'reply',
                'bundle_id' => $childOwnBundle->id,
            ])
            ->assertSessionHasNoErrors();

        // Simulator `leave` uses real active Master lock + old_chat_member, and private chart returns `private` Cache-Control
        LockChannel::query()->create([
            'bot_id' => null,
            'channel_identifier' => '@real_master_lock',
            'kind' => 'public',
            'is_active' => true,
        ]);
        config(['hajibot.engine.url' => 'http://rust-engine.test:8088']);
        $capturedUpdate = null;
        Http::fake([
            'http://rust-engine.test:8088/internal/v1/simulate/master' => function (ClientRequest $r) use (&$capturedUpdate) {
                $capturedUpdate = $r->data()['update'] ?? null;

                return Http::response(['ok' => true, 'calls' => []], 200);
            },
        ]);
        $this->actingAs($owner)
            ->postJson(route('admin.simulator.dispatch'), [
                'mode' => 'sandbox',
                'actor' => 'user',
                'input_type' => 'leave',
            ])
            ->assertOk();
        $this->assertSame('member', $capturedUpdate['chat_member']['old_chat_member']['status'] ?? null);
        $this->assertSame('real_master_lock', $capturedUpdate['chat_member']['chat']['username'] ?? null);

        // Private bot chart sends `private` Cache-Control
        $chartResp = $this->actingAs($owner)->get(route('tools.chart', ['bot_id' => $bot->id]))->assertOk();
        $this->assertStringContainsString('private', (string) $chartResp->headers->get('Cache-Control'));

        // Reserved command `help` rejected in Master Bot builder
        $this->actingAs($owner)
            ->post(route('admin.builder.flows.store'), [
                'name' => 'Help Override',
                'trigger_type' => 'command',
                'trigger_value' => 'help',
                'response_text' => 'blocked',
            ])
            ->assertSessionHasErrors('trigger_value');
    }
}
