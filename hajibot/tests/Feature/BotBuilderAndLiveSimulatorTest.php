<?php

namespace Tests\Feature;

use App\Models\BotFlow;
use App\Models\MediaBundle;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BotBuilderAndLiveSimulatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_builder_and_simulator_enforce_rbac_and_reject_reserved_commands(): void
    {
        $regular = User::query()->forceCreate(['name' => 'User', 'email' => 'u@t.com', 'password' => 'secret123', 'role' => 'user']);
        $mediaAdmin = User::query()->forceCreate(['name' => 'Media', 'email' => 'm@t.com', 'password' => 'secret123', 'role' => 'admin', 'permissions' => ['media']]);
        $settingsAdmin = User::query()->forceCreate(['name' => 'Settings', 'email' => 's@t.com', 'password' => 'secret123', 'role' => 'admin', 'permissions' => ['settings']]);
        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'email' => 'o@t.com', 'password' => 'secret123', 'role' => 'owner']);

        $this->actingAs($regular)->get('/admin/builder')->assertStatus(403);
        $this->actingAs($mediaAdmin)->get('/admin/builder')->assertStatus(403);
        $this->actingAs($mediaAdmin)->get('/admin/simulator')->assertStatus(403);

        // ادمین دارای دسترسی settings می‌تواند وارد سازنده و شبیه‌ساز ایزوله شود، اما اجازه حالت live یا sync مالک را ندارد
        $this->actingAs($settingsAdmin)->get('/admin/builder')->assertOk();
        $this->actingAs($settingsAdmin)->get('/admin/simulator')->assertOk();
        $this->actingAs($settingsAdmin)->postJson('/admin/simulator/dispatch', [
            'mode' => 'live',
            'actor' => 'user',
            'input_type' => 'text',
            'text' => '/start',
        ])->assertStatus(403);
        $this->actingAs($settingsAdmin)->post('/admin/builder/sync-commands')->assertStatus(403);

        // دستور رزروشده start/panel نباید قابل بازنویسی باشد
        $this->actingAs($owner)->post('/admin/builder/flows', [
            'name' => 'بد',
            'trigger_type' => 'command',
            'trigger_value' => '/start',
            'response_text' => 'override attempt',
        ])->assertSessionHasErrors('trigger_value');
    }

    public function test_web_bot_builder_customizes_bot_and_syncs_commands_live(): void
    {
        Http::fake(['https://api.telegram.org/*' => fn () => Http::response(['ok' => true, 'result' => true])]);
        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'role' => 'owner']);

        $bundle = MediaBundle::query()->create(['code' => 'GUIDE1', 'title' => 'فایل راهنما', 'is_active' => true, 'is_public' => true]);
        $bundle->items()->create(['source' => 'telegram', 'type' => 'document', 'telegram_file_id' => 'DOC_G1']);

        $this->actingAs($owner)->post('/admin/builder/config', [
            'start_text' => 'خوش آمدید {NAME} — تعداد بسته‌ها: {BUNDLE_COUNT}',
            'top_active' => '1',
            'btn_top_label' => '🔥 محبوب‌ترین فایل‌ها',
            'contact_active' => '1',
            'btn_contact_label' => '📞 تماس با پشتیبانی',
            'show_site_button' => '1',
            'btn_site_label' => '🌐 سایت رسمی',
            'fallback_text' => 'پیام نامعتبر؛ لطفا دکمه‌ها را بزنید.',
            'channel_post_footer' => 'عضو کانال شوید',
            'welcome_inline_json' => json_encode([
                ['text' => 'دریافت فایل ویژه', 'type' => 'bundle', 'value' => 'GUIDE1', 'row' => 0],
                ['text' => 'ورود به آرشیو', 'type' => 'site', 'value' => '', 'row' => 1],
                ['text' => 'لینک ناامن XSS', 'type' => 'url', 'value' => 'javascript:alert(1)', 'row' => 2],
            ], JSON_UNESCAPED_UNICODE),
        ])->assertRedirect();

        $savedWelcome = (string) app(SettingService::class)->raw('welcome_inline_buttons', '[]');
        $this->assertStringNotContainsString('javascript:', $savedWelcome);

        // ساخت دستور سفارشی /guide و دکمه منو و کلیدواژه (help جزو دستورات رزروشده است)
        $this->actingAs($owner)->post('/admin/builder/flows', [
            'name' => 'راهنمای اختصاصی',
            'trigger_type' => 'command',
            'trigger_value' => 'guide',
            'response_text' => 'این راهنمای اختصاصی است {NAME}',
            'show_in_bot_commands' => '1',
            'is_active' => '1',
            'sort_order' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($owner)->post('/admin/builder/flows', [
            'name' => 'منوی قوانین',
            'trigger_type' => 'button',
            'trigger_value' => '📜 قوانین ربات',
            'response_text' => 'قوانین شماره ۱ و ۲',
            'inline_buttons_json' => json_encode([
                ['text' => 'بسته راهنما', 'type' => 'bundle', 'value' => 'GUIDE1', 'row' => 0],
            ], JSON_UNESCAPED_UNICODE),
            'show_in_main_menu' => '1',
            'sort_order' => 2,
        ])->assertRedirect();

        $flow = BotFlow::query()->where('trigger_value', '📜 قوانین ربات')->firstOrFail();
        $this->actingAs($owner)->put("/admin/builder/flows/{$flow->id}", [
            'name' => 'منوی قوانین ویرایش‌شده',
            'trigger_type' => 'button',
            'trigger_value' => '📜 قوانین ربات',
            'response_text' => 'قوانین به‌روزشده ربات',
            'inline_buttons_json' => json_encode([
                ['text' => 'بسته راهنما', 'type' => 'bundle', 'value' => 'GUIDE1', 'row' => 0],
            ], JSON_UNESCAPED_UNICODE),
            'show_in_main_menu' => '1',
            'is_active' => '1',
            'sort_order' => 2,
        ])->assertRedirect();

        // همگام‌سازی منوی دستورات با تلگرام
        $this->actingAs($owner)->post('/admin/builder/sync-commands')->assertRedirect();
        Http::assertSent(function (ClientRequest $r): bool {
            if (! str_ends_with($r->url(), '/setMyCommands')) {
                return false;
            }
            $cmds = (string) ($r->data()['commands'] ?? '');

            return str_contains($cmds, '"command":"help"')
                && str_contains($cmds, '"command":"guide"')
                && str_contains($cmds, '"command":"weblogin"');
        });
    }

    public function test_simulator_sandbox_and_live_mode_delegate_to_rust_engine(): void
    {
        config([
            'hajibot.engine.url' => 'http://rust-engine.test:8088',
            'hajibot.engine.secret' => 'sim-sec',
        ]);
        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'role' => 'owner']);

        Http::fake([
            'http://rust-engine.test:8088/internal/v1/simulate/master' => fn (ClientRequest $r) => Http::response([
                'ok' => true,
                'mode' => $r->data()['mode'] ?? 'sandbox',
                'duration_ms' => 1,
                'calls' => [['method' => 'sendMessage', 'params' => ['text' => 'پاسخ شبیه‌ساز Rust'], 'sandbox' => ($r->data()['mode'] ?? 'sandbox') === 'sandbox']],
                'user_state' => ['telegram_id' => 111, 'role' => 'owner', 'step' => null],
            ], 200),
        ]);

        $startRes = $this->actingAs($owner)->postJson('/admin/simulator/dispatch', [
            'mode' => 'sandbox',
            'actor' => 'user',
            'input_type' => 'text',
            'text' => '/start',
            'fake_join' => 'member',
        ])->assertOk();
        $this->assertSame('sandbox', $startRes->json('mode'));
        $this->assertNotEmpty($startRes->json('calls'));

        $this->actingAs($owner)->postJson('/admin/simulator/reset')->assertOk()->assertJson(['ok' => true]);

        $liveRes = $this->actingAs($owner)->postJson('/admin/simulator/dispatch', [
            'mode' => 'live',
            'actor' => 'owner',
            'input_type' => 'text',
            'text' => '/pingbot',
        ])->assertOk();
        $this->assertSame('live', $liveRes->json('mode'));
        $this->assertFalse($liveRes->json('calls.0.sandbox'));
    }
}
