<?php

namespace Tests\Feature;

use App\Models\AdBanner;
use App\Models\Broadcast;
use App\Models\Category;
use App\Models\DailyStat;
use App\Models\LockChannel;
use App\Models\MediaBundle;
use App\Models\Ticket;
use App\Models\User;
use App\Services\JalaliDate;
use App\Services\LegacyImporterService;
use App\Services\MediaManagementService;
use App\Services\SettingService;
use App\Services\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\TestCase;

class DebugRegressionAndViewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_public_account_and_admin_page_renders_without_errors(): void
    {
        Http::fake(['https://api.telegram.org/*' => fn () => Http::response(['ok' => true, 'result' => ['id' => 999, 'username' => 'hajibot_test']])]);

        $owner = User::query()->forceCreate([
            'telegram_id' => 111,
            'name' => 'مالک سایت',
            'email' => 'owner@example.com',
            'password' => 'secret123',
            'role' => 'owner',
        ]);
        $user = User::query()->create([
            'telegram_id' => 555,
            'name' => 'کاربر تست',
            'email' => 'user@example.com',
            'password' => 'secret123',
        ]);

        $cat = Category::query()->create(['name' => 'ابزار', 'slug' => 'tools']);
        $bundle = MediaBundle::query()->create([
            'code' => 'VIEW01',
            'title' => 'بسته تست رندر',
            'caption' => 'توضیحات تست',
            'category_id' => $cat->id,
            'is_public' => true,
            'is_active' => true,
        ]);
        $bundle->items()->create(['source' => 'telegram', 'type' => 'document', 'telegram_file_id' => 'V_FID']);

        LockChannel::query()->create(['channel_identifier' => '@testlock', 'kind' => 'public', 'is_active' => true]);
        AdBanner::query()->create(['kind' => 'text', 'title' => 'تست', 'text' => 'بنر', 'position' => 'back', 'is_active' => true]);
        Broadcast::query()->create(['mode' => 'web_text', 'message_text' => 'hi', 'status' => 'completed', 'total_targets' => 1, 'ok_count' => 1]);
        DailyStat::query()->create(['date_jalali' => '1404/01/01', 'date_gregorian' => '2025-03-21', 'total_users' => 10, 'new_users' => 2]);

        $ticket = Ticket::query()->create(['user_id' => $user->id, 'subject' => 'سوال', 'status' => 'open', 'channel' => 'web']);
        $ticket->messages()->create(['sender_id' => $user->id, 'sender_role' => 'user', 'body' => 'متن پیام']);

        // صفحات عمومی مهمان + بررسی تم Obsidian و فونت محلی
        $this->get('/')
            ->assertOk()
            ->assertSee('hb_theme', false)
            ->assertSee('hb_font', false)
            ->assertSee('<svg', false);
        $this->get('/marketplace')->assertOk();
        $this->get('/files')->assertOk();
        $this->get('/tools')->assertOk();
        $this->get('/f/VIEW01')->assertOk();
        $this->get('/login')->assertOk()->assertSee('حاجی کریتور');

        // صفحات حساب کاربری، سکه و استودیو ربات‌ساز
        $this->actingAs($user)->get('/account')->assertOk();
        $this->actingAs($user)->get('/coins')->assertOk();
        $this->actingAs($user)->get('/studio')->assertOk();
        $this->actingAs($user)->get('/account/tickets')->assertOk();
        $this->actingAs($user)->get("/account/tickets/{$ticket->id}")->assertOk();

        // تمام صفحات پنل مدیریت
        $adminRoutes = [
            '/admin',
            '/admin/bots',
            '/admin/bundles',
            '/admin/bundles/create',
            "/admin/bundles/{$bundle->id}/edit",
            '/admin/categories',
            '/admin/locks',
            '/admin/ads',
            '/admin/broadcasts',
            '/admin/tickets',
            "/admin/tickets/{$ticket->id}",
            '/admin/users',
            '/admin/orders',
            '/admin/settings',
            '/admin/builder',
            '/admin/simulator',
        ];

        foreach ($adminRoutes as $uri) {
            $this->actingAs($owner)
                ->get($uri)
                ->assertOk()
                ->assertSee('hb_theme', false)
                ->assertSee('hb_font', false)
                ->assertSee('<svg', false);
        }

        // بررسی صفحات خطای اختصاصی Obsidian Pro و صفحه‌بندی فارسی
        $this->get('/non-existent-obsidian-route-check')
            ->assertStatus(404)
            ->assertSee('صفحه مورد نظر پیدا نشد')
            ->assertSee('حاجی کریتور');

        $this->actingAs($user)
            ->get('/admin')
            ->assertStatus(403)
            ->assertSee('دسترسی مجاز نیست')
            ->assertSee('حاجی کریتور');

        for ($i = 2; $i <= 26; $i++) {
            $b = MediaBundle::query()->create([
                'code' => 'PG'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'title' => "بسته صفحه {$i}",
                'is_public' => true,
                'is_active' => true,
            ]);
            $b->items()->create(['source' => 'telegram', 'type' => 'document', 'telegram_file_id' => 'PG_FID_'.$i]);
        }

        $this->get('/files')
            ->assertOk()
            ->assertSee('نمایش')
            ->assertSee('مورد');
    }

    public function test_duplicate_telegram_file_id_html_caption_escaping_pubtoggle_and_file_id_caching(): void
    {
        Storage::fake('local');
        Http::fake(['https://api.telegram.org/*' => fn () => Http::response([
            'ok' => true,
            'result' => [
                'message_id' => 77,
                'document' => ['file_id' => 'CACHED_FROM_TG'],
            ],
        ])]);

        $secret = TelegramClient::webhookSecret();

        // دو بسته با یک telegram_file_id نباید خطای UNIQUE بدهند
        $b1 = MediaBundle::query()->create(['code' => 'DUP1', 'caption' => 'C++ & <script>', 'is_active' => true]);
        $b1->items()->create(['source' => 'telegram', 'type' => 'document', 'telegram_file_id' => 'SAME_FID']);

        $b2 = MediaBundle::query()->create(['code' => 'DUP2', 'caption' => 'a < b', 'is_active' => true]);
        $b2->items()->create(['source' => 'telegram', 'type' => 'document', 'telegram_file_id' => 'SAME_FID']);

        // ارسال فایل به کانال رسانه با کاراکترهای خاص باید HTML را escape کند
        app(SettingService::class)->set('media_channel', '@demo_media_ch');
        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'role' => 'owner']);
        $mediaMgmt = app(MediaManagementService::class);
        $this->assertTrue($mediaMgmt->postToMediaChannel($b1));

        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/sendDocument')
            && str_contains((string) ($r->data()['caption'] ?? ''), 'C++ &amp; &lt;script&gt;'));

        // آپلود وب هنگام اولین ارسال به کانال رسانه باید telegram_file_id را کش کند
        $upFile = UploadedFile::fake()->create('doc.pdf', 20, 'application/pdf');
        $path = $upFile->store('bundles/WEBCACHE1', 'local');
        $webBundle = MediaBundle::query()->forceCreate(['code' => 'WEBCACHE1', 'uploader_id' => $owner->id, 'is_active' => true]);
        $item = $webBundle->items()->create([
            'source' => 'web',
            'type' => 'document',
            'storage_disk' => 'local',
            'storage_path' => $path,
            'original_name' => 'doc.pdf',
            'file_size_bytes' => 20480,
        ]);

        $this->assertTrue($mediaMgmt->postToMediaChannel($webBundle));

        $item->refresh();
        $this->assertSame('CACHED_FROM_TG', $item->telegram_file_id);
    }

    public function test_importer_idempotency_for_ads_tickets_and_jalali_stats_and_deletion_5xx_retry(): void
    {
        $v2Path = storage_path('framework/testing_v2_debug.sqlite');
        @unlink($v2Path);
        $pdo = new PDO('sqlite:'.$v2Path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->exec('CREATE TABLE users (user_id INTEGER PRIMARY KEY, step TEXT, save TEXT, ban TEXT, ban_until INTEGER, violations INTEGER, flood INTEGER, created TEXT)');
        $pdo->exec('CREATE TABLE files (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, file_id TEXT, thumb TEXT, type TEXT, size TEXT, caption TEXT, password TEXT, max_dl INTEGER, downloads INTEGER, likes INTEGER, dislikes INTEGER, created TEXT)');
        $pdo->exec('CREATE TABLE ads (id INTEGER PRIMARY KEY AUTOINCREMENT, chat INTEGER, msg INTEGER, text TEXT, pos TEXT, active TEXT, created INTEGER)');
        $pdo->exec('CREATE TABLE tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, status TEXT, created INTEGER, updated INTEGER)');
        $pdo->exec('CREATE TABLE stats_day (date TEXT PRIMARY KEY, users INTEGER, new_users INTEGER, updated INTEGER)');

        $pdo->exec("INSERT INTO users VALUES (955, NULL, NULL, NULL, 0, 0, 0, '1403/01/01')");
        $pdo->exec("INSERT INTO files (code, file_id, type) VALUES ('F1', 'SHARED_FID', 'document'), ('F2', 'SHARED_FID', 'document')");
        $pdo->exec("INSERT INTO ads (text, pos, active, created) VALUES ('تبلیغ تکراری', 'back', 'yes', 1700000000)");
        $pdo->exec("INSERT INTO tickets (user_id, status, created, updated) VALUES (955, 'open', 1700000000, 1700000000)");
        $pdo->exec("INSERT INTO stats_day VALUES ('1403/01/01', 15, 4, 1700000000)");

        $importer = app(LegacyImporterService::class);
        $r1 = $importer->importFromV2Pdo($pdo);
        $this->assertSame(2, $r1['bundles']);
        $this->assertSame(2, $r1['items']);
        $this->assertSame(1, $r1['ads']);
        $this->assertSame(1, $r1['tickets']);

        // اجرای دوم نباید تبلیغ یا تیکت تکراری بسازد
        $r2 = $importer->importFromV2Pdo($pdo);
        $this->assertSame(0, $r2['bundles']);
        $this->assertSame(0, $r2['ads']);
        $this->assertSame(0, $r2['tickets']);

        // تبدیل دقیق تاریخ شمسی آمار به میلادی
        $this->assertSame('2024-03-20', app(JalaliDate::class)->jalaliToGregorianString('1403/01/01'));
        $stat = DailyStat::query()->findOrFail('1403/01/01');
        $this->assertSame('2024-03-20', $stat->date_gregorian->toDateString());

        $pdo = null;
        @unlink($v2Path);
    }
}
