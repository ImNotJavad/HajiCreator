<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MediaBundle;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AuthTokenService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PublicSiteAndAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_catalog_filters_and_hides_unlisted_bundles_and_escapes_xss(): void
    {
        $cat = Category::query()->create(['name' => 'آموزشی', 'slug' => 'edu']);
        $public = MediaBundle::query()->create([
            'code' => 'PUB11',
            'title' => 'جزوه لاراول',
            'caption' => '<script>alert(1)</script> کپشن امن',
            'category_id' => $cat->id,
            'is_public' => true,
            'is_active' => true,
        ]);
        $public->items()->create(['source' => 'web', 'type' => 'document', 'file_size_bytes' => 1024]);

        MediaBundle::query()->create([
            'code' => 'PRIV99',
            'title' => 'فایل مخفی خصوصی',
            'is_public' => false,
            'is_active' => true,
        ]);

        $this->get('/')->assertOk()->assertSee('جزوه لاراول')->assertDontSee('فایل مخفی خصوصی');
        $this->get('/files?q=لاراول&category=edu')->assertOk()->assertSee('PUB11')->assertDontSee('PRIV99');

        $resp = $this->get('/f/PUB11');
        $resp->assertOk()
            ->assertSee('<svg', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_password_gate_signed_web_download_and_telegram_proxy_download(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('bundles/LOCK77/hello.txt', 'SECRET-CONTENT');

        $bundle = MediaBundle::query()->create([
            'code' => 'LOCK77',
            'password' => 'legacy123',
            'max_downloads' => 1,
            'is_public' => true,
            'is_active' => true,
        ]);
        $item = $bundle->items()->create([
            'source' => 'web',
            'type' => 'document',
            'storage_disk' => 'local',
            'storage_path' => 'bundles/LOCK77/hello.txt',
            'original_name' => 'hello.txt',
            'mime_type' => 'text/plain',
            'file_size_bytes' => 14,
        ]);

        // بدون امضا 403
        $this->get("/download/LOCK77/{$item->id}")->assertStatus(403);

        // با امضا ولی بدون باز کردن پسورد 403
        $signed = URL::temporarySignedRoute('files.download', now()->addMinutes(10), ['bundle' => 'LOCK77', 'item' => $item->id]);
        $this->get($signed)->assertStatus(403);

        // پسورد اشتباه
        $this->post('/f/LOCK77/unlock', ['password' => 'nope'])->assertSessionHasErrors('password');

        // پسورد صحیح (لگاسی -> ارتقا به bcrypt)
        $this->post('/f/LOCK77/unlock', ['password' => 'legacy123'])->assertRedirect('/f/LOCK77');
        $bundle->refresh();
        $this->assertTrue(Hash::check('legacy123', (string) $bundle->password));

        // دانلود موفق
        $dl = $this->get($signed);
        $dl->assertOk();
        $this->assertSame('SECRET-CONTENT', $dl->streamedContent());

        // سقف max_downloads=1 پر شده -> دانلود دوم 403
        $this->get($signed)->assertStatus(403);

        // پروکسی دانلود مستقیم فایل تلگرامی از وب (زیر ۲۰ مگابایت مجاز، بالای ۲۰ مگابایت مسدود)
        Http::fake([
            'https://api.telegram.org/bot*/getFile*' => fn () => Http::response([
                'ok' => true,
                'result' => ['file_id' => 'TG_PROXY_1', 'file_path' => 'documents/proxy.pdf'],
            ]),
            'https://api.telegram.org/file/bot*' => fn () => Http::response('PROXY-BYTES', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $tgBundle = MediaBundle::query()->create(['code' => 'TGWEB1', 'is_public' => true, 'is_active' => true]);
        $tgItem = $tgBundle->items()->create([
            'source' => 'telegram',
            'type' => 'document',
            'telegram_file_id' => 'TG_PROXY_1',
            'original_name' => 'guide.pdf',
            'file_size_bytes' => 1024,
        ]);
        $tgSigned = URL::temporarySignedRoute('files.download', now()->addMinutes(10), ['bundle' => 'TGWEB1', 'item' => $tgItem->id]);
        $tgDl = $this->get($tgSigned);
        $tgDl->assertOk();
        $this->assertSame('PROXY-BYTES', $tgDl->streamedContent());
        $tgBundle->refresh();
        $this->assertSame(1, $tgBundle->downloads_count);

        $bigItem = $tgBundle->items()->create([
            'source' => 'telegram',
            'type' => 'document',
            'telegram_file_id' => 'TG_BIG_1',
            'file_size_bytes' => 25 * 1024 * 1024,
        ]);
        $bigSigned = URL::temporarySignedRoute('files.download', now()->addMinutes(10), ['bundle' => 'TGWEB1', 'item' => $bigItem->id]);
        $this->get($bigSigned)->assertStatus(403);
    }

    public function test_telegram_otp_and_widget_login_and_two_way_tickets(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => fn () => Http::response(['ok' => true, 'result' => ['id' => 999, 'username' => 'hajibot_test', 'message_id' => 11]]),
        ]);

        // صدور کد OTP از سرویس احراز هویت (در تولید توسط ربات Rust /weblogin تولید می‌شود)
        $tgUser = app(AuthTokenService::class)->findOrCreateTelegramUser(888, 'WebUser', 'webuser');
        $otp = app(AuthTokenService::class)->issueOtp($tgUser);
        $this->assertNotEmpty($otp);

        // ورود با OTP به سایت
        $this->post('/auth/otp', ['code' => $otp])->assertRedirect('/account');
        $this->assertAuthenticated();
        $user = User::query()->where('telegram_id', 888)->firstOrFail();

        // استفاده مجدد از OTP باید رد شود
        $this->post('/logout');
        $this->post('/auth/otp', ['code' => $otp])->assertSessionHasErrors('code');

        // تست Telegram Login Widget با HMAC معتبر و دستکاری‌شده
        $widget = [
            'id' => 888,
            'first_name' => 'WebUser',
            'username' => 'webuser',
            'auth_date' => time(),
        ];
        $pairs = [];
        foreach ($widget as $k => $v) {
            $pairs[] = $k.'='.$v;
        }
        sort($pairs);
        $widget['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash('sha256', config('hajibot.bot.token'), true));

        $this->get('/auth/telegram/callback?'.http_build_query(array_merge($widget, ['hash' => 'bad'])))->assertRedirect('/login');
        $this->get('/auth/telegram/callback?'.http_build_query($widget))->assertRedirect('/account');

        // ثبت تیکت در پنل کاربری و بررسی اعلان تلگرامی
        $this->actingAs($user)->post('/account/tickets', [
            'subject' => 'سوال وب',
            'body' => 'سلام این یک تیکت از سایت است',
        ])->assertRedirect();

        $this->assertDatabaseHas('tickets', ['user_id' => $user->id, 'subject' => 'سوال وب', 'channel' => 'web']);
        $this->assertDatabaseHas('ticket_messages', ['sender_id' => $user->id, 'body' => 'سلام این یک تیکت از سایت است']);

        $ticketId = (int) Ticket::query()->where('user_id', $user->id)->value('id');
        $this->actingAs($user)->post("/account/tickets/{$ticketId}/reply", ['body' => 'پاسخ پیگیری کاربر'])->assertRedirect();
        $this->assertDatabaseHas('ticket_messages', ['ticket_id' => $ticketId, 'body' => 'پاسخ پیگیری کاربر']);

        $other = User::query()->create(['name' => 'Other', 'email' => 'other@test.com', 'password' => 'secret123']);
        $this->actingAs($other)->get("/account/tickets/{$ticketId}")->assertStatus(403);

        // لایک روی سایت (یک‌بارمصرف)
        app(SettingService::class)->set('like_active', 'on');
        $bundle = MediaBundle::query()->create(['code' => 'WEBRL1', 'is_public' => true, 'is_active' => true]);
        $this->actingAs($user)->post('/f/WEBRL1/react', ['is_like' => 1]);
        $this->actingAs($user)->post('/f/WEBRL1/react', ['is_like' => 0]);
        $bundle->refresh();
        $this->assertSame(1, $bundle->likes_count);
        $this->assertSame(0, $bundle->dislikes_count);
    }
}
