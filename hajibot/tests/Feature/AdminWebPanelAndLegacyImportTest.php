<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\LockChannel;
use App\Models\MediaBundle;
use App\Models\User;
use App\Services\LegacyImporterService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\TestCase;

class AdminWebPanelAndLegacyImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_panel_enforces_owner_and_granular_subadmin_permissions(): void
    {
        $regular = User::query()->forceCreate(['name' => 'Regular', 'email' => 'u@test.com', 'password' => 'secret123', 'role' => 'user']);
        $subAdmin = User::query()->forceCreate([
            'name' => 'MediaMod',
            'email' => 'mod@test.com',
            'password' => 'secret123',
            'role' => 'admin',
            'permissions' => ['media'],
        ]);
        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'email' => 'owner@test.com', 'password' => 'secret123', 'role' => 'owner']);

        $this->get('/admin')->assertRedirect('/login');
        $this->actingAs($regular)->get('/admin')->assertStatus(403);

        // ساب‌ادمین فقط به media دسترسی دارد، نه users/settings/broadcasts/upload
        $this->actingAs($subAdmin)->get('/admin')->assertOk();
        $this->actingAs($subAdmin)->get('/admin/bundles')->assertOk();
        $this->actingAs($subAdmin)->get('/admin/users')->assertStatus(403);
        $this->actingAs($subAdmin)->get('/admin/settings')->assertStatus(403);
        $this->actingAs($subAdmin)->get('/admin/bundles/create')->assertStatus(403);

        // مالک می‌تواند نقش و دسترسی را تغییر دهد و بن کند (ولی خودش قابل بن نیست)
        $this->actingAs($subAdmin)->post("/admin/users/{$regular->id}/role", ['role' => 'admin'])->assertStatus(403);
        $this->actingAs($owner)->post("/admin/users/{$regular->id}/role", [
            'role' => 'admin',
            'permissions' => ['tickets', 'locks'],
        ])->assertRedirect();
        $regular->refresh();
        $this->assertSame('admin', $regular->role);
        $this->assertSame(['tickets', 'locks'], $regular->permissions);

        $this->actingAs($owner)->post("/admin/users/{$owner->id}/ban")->assertStatus(403);
    }

    public function test_admin_can_upload_web_bundle_manage_locks_ads_settings_and_export_csv(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Http::fake(['https://api.telegram.org/*' => fn () => Http::response(['ok' => true, 'result' => ['message_id' => 42, 'document' => ['file_id' => 'TG_CACHED_1']]])]);

        $owner = User::query()->forceCreate(['telegram_id' => 111, 'name' => 'Owner', 'role' => 'owner']);
        $cat = Category::query()->create(['name' => 'نرم‌افزار', 'slug' => 'apps']);

        app(SettingService::class)->set('media_channel', '@web_media_ch');

        $file = UploadedFile::fake()->create('setup.zip', 100, 'application/zip');
        // کد ناامن/نامعتبر برای دیپ‌لینک تلگرام باید توسط اعتبارسنجی رد شود
        $this->actingAs($owner)->post('/admin/bundles', [
            'title' => '=CSVTEST',
            'code' => '=BAD',
            'files' => [$file],
        ])->assertSessionHasErrors('code');

        $this->actingAs($owner)->post('/admin/bundles', [
            'title' => '=CSVTEST',
            'code' => 'CSVWEB1',
            'caption' => 'آپلود از پنل وب',
            'category_id' => $cat->id,
            'is_public' => '1',
            'post_to_channel' => '1',
            'files' => [$file],
        ])->assertRedirect();

        $bundle = MediaBundle::query()->where('code', 'CSVWEB1')->firstOrFail();
        $this->assertDatabaseHas('media_items', [
            'bundle_id' => $bundle->id,
            'source' => 'web',
            'telegram_file_id' => 'TG_CACHED_1',
        ]);

        // خروجی CSV باید فرمول‌های =/+/-/@ را خنثی کند
        $csvResp = $this->actingAs($owner)->get('/admin/bundles/export/csv');
        $csvResp->assertOk();
        $this->assertStringContainsString("'=CSVTEST", $csvResp->getContent());

        // حذف گروهی بسته‌ها از پنل وب
        $trash = MediaBundle::query()->create(['code' => 'TRASH1', 'is_active' => true]);
        $this->actingAs($owner)->post('/admin/bundles/bulk-delete', ['ids' => [$trash->id]])->assertRedirect();
        $this->assertDatabaseMissing('media_bundles', ['id' => $trash->id]);

        // ایجاد قفل، بنر و تغییر تنظیمات از پنل وب
        $this->actingAs($owner)->post('/admin/locks', [
            'channel_identifier' => '@weblock',
            'kind' => 'public',
        ])->assertRedirect();
        $this->assertTrue(LockChannel::query()->where('channel_identifier', '@weblock')->exists());

        $this->actingAs($owner)->post('/admin/ads', [
            'kind' => 'text',
            'title' => 'بنر وب',
            'text' => 'متن تبلیغ',
            'position' => 'front',
        ])->assertRedirect();
        $this->assertDatabaseHas('ad_banners', ['title' => 'بنر وب', 'position' => 'front']);

        // تست health endpoint
        $this->get('/health?key=wrong')->assertStatus(403);
        $this->get('/health?key=TEST-KEY')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_legacy_importer_migrates_v2_and_v1_databases_idempotently(): void
    {
        $v2Path = storage_path('framework/testing_v2_legacy.sqlite');
        @unlink($v2Path);
        $pdo = new PDO('sqlite:'.$v2Path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->exec('CREATE TABLE users (user_id INTEGER PRIMARY KEY, step TEXT, save TEXT, ban TEXT, ban_until INTEGER, violations INTEGER, flood INTEGER, created TEXT)');
        $pdo->exec('CREATE TABLE admins (user_id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE files (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, file_id TEXT, thumb TEXT, type TEXT, size TEXT, caption TEXT, password TEXT, max_dl INTEGER, downloads INTEGER, likes INTEGER, dislikes INTEGER, created TEXT)');
        $pdo->exec('CREATE TABLE file_downloads (code TEXT, user_id INTEGER, first_at INTEGER)');
        $pdo->exec('CREATE TABLE ads (id INTEGER PRIMARY KEY AUTOINCREMENT, chat INTEGER, msg INTEGER, text TEXT, pos TEXT, active TEXT, created INTEGER)');
        $pdo->exec('CREATE TABLE tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, status TEXT, created INTEGER, updated INTEGER)');
        $pdo->exec('CREATE TABLE stats_day (date TEXT PRIMARY KEY, users INTEGER, new_users INTEGER, updated INTEGER)');
        $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY, status TEXT, start_text TEXT, channels TEXT, temp_channels TEXT, seen_channel TEXT)');

        $pdo->exec("INSERT INTO users VALUES (901, NULL, NULL, NULL, 0, 0, 0, '1404/01/01')");
        $pdo->exec('INSERT INTO admins VALUES (901)');
        $pdo->exec("INSERT INTO files (code, file_id, type, size, caption, password, max_dl, downloads) VALUES ('MIGV2', 'FID_MIG', 'document', '2 MB', 'از نسخه ۲', 'oldplain', 5, 2)");
        $pdo->exec("INSERT INTO file_downloads VALUES ('MIGV2', 901, 1700000000)");
        $pdo->exec("INSERT INTO ads (text, pos, active, created) VALUES ('تبلیغ قدیم', 'front', 'yes', 1700000000)");
        $pdo->exec("INSERT INTO tickets (user_id, status, created, updated) VALUES (901, 'open', 1700000000, 1700000000)");
        $pdo->exec("INSERT INTO stats_day VALUES ('1404/01/01', 10, 3, 1700000000)");
        $futureTs = time() + 3600;
        $pdo->exec("INSERT INTO settings VALUES (1, 'on', 'خوش آمد v2', '@oldlock', '@oldtemp:{$futureTs}', '@oldseen')");

        $importer = app(LegacyImporterService::class);
        $res1 = $importer->importFromV2Pdo($pdo);
        $this->assertSame(1, $res1['users']);
        $this->assertSame(1, $res1['admins']);
        $this->assertSame(1, $res1['bundles']);
        $this->assertSame(1, $res1['downloads']);

        // اجرای دوم idempotent است و فایل تکراری نمی‌سازد
        $res2 = $importer->importFromV2Pdo($pdo);
        $this->assertSame(0, $res2['bundles']);

        $this->assertDatabaseHas('users', ['telegram_id' => 901, 'role' => 'admin']);
        $this->assertDatabaseHas('media_bundles', ['code' => 'MIGV2', 'downloads_count' => 2, 'max_downloads' => 5]);
        $this->assertDatabaseHas('lock_channels', ['channel_identifier' => '@oldlock', 'kind' => 'public']);
        $this->assertDatabaseHas('lock_channels', ['channel_identifier' => '@oldtemp', 'kind' => 'temp']);
        $this->assertDatabaseHas('lock_channels', ['channel_identifier' => '@oldseen', 'kind' => 'seen']);

        // همچنین جدول v1 dlfile
        $pdo->exec('CREATE TABLE dlfile (code TEXT, file_id TEXT, type TEXT, file_size TEXT, caption TEXT, password TEXT, max_download INTEGER, number_download INTEGER, time TEXT)');
        $pdo->exec("INSERT INTO dlfile VALUES ('V1OLD', 'FID_V1', 'video', '10 MB', 'ویدیو v1', 'pw', 3, 1, '1402')");
        $v1Res = $importer->importLegacyMediaTable($pdo, 'dlfile', 'dlfile');
        $this->assertSame(1, $v1Res['imported']);
        $this->assertDatabaseHas('media_bundles', ['code' => 'V1OLD', 'downloads_count' => 1]);

        $pdo = null;
        @unlink($v2Path);
    }
}
