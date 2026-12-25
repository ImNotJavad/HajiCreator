<?php

namespace Database\Seeders;

use App\Models\BotKvEntry;
use App\Models\BotListing;
use App\Models\BotMember;
use App\Models\BotSupportMessage;
use App\Models\Category;
use App\Models\DailyStat;
use App\Models\ManagedBot;
use App\Models\MediaBundle;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\JalaliDate;
use App\Services\MultiBotService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

class DemoSeeder extends Seeder
{
    public const DEMO_EMAIL = 'demo@hajicreator.local';

    public const DEMO_PASSWORD = 'demo123456';

    /**
     * Seed a safe, tokenless 60-second local demo workspace (local/testing only).
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('DemoSeeder is strictly restricted to local and testing environments.');
        }

        $this->call(DatabaseSeeder::class);

        $jalali = app(JalaliDate::class);
        $todayJalali = $jalali->today();

        $owner = User::query()->where('email', self::DEMO_EMAIL)->first();
        if (! $owner) {
            $owner = new User;
            $owner->forceFill([
                'telegram_id' => 900001001,
                'name' => 'ادمین دمو حاجی‌کریتور',
                'telegram_username' => 'hajicreator_demo',
                'email' => self::DEMO_EMAIL,
                'password' => Hash::make(self::DEMO_PASSWORD),
                'role' => 'owner',
                'coins' => 2500,
                'bot_slots' => 5,
                'is_banned' => false,
                'joined_jalali' => $todayJalali,
            ])->save();
        }

        // Seed realistic sample users for dashboard & CRM metrics
        $sampleUsers = [
            ['telegram_id' => 900001002, 'name' => 'سارا رضایی', 'username' => 'sara_dev', 'coins' => 420],
            ['telegram_id' => 900001003, 'name' => 'امیرحسین کریمی', 'username' => 'amir_rust', 'coins' => 890],
            ['telegram_id' => 900001004, 'name' => 'نگار محمدی', 'username' => 'negar_studio', 'coins' => 310],
            ['telegram_id' => 900001005, 'name' => 'پویا احمدی', 'username' => 'pouya_bot', 'coins' => 150],
        ];
        foreach ($sampleUsers as $u) {
            if (! User::query()->where('telegram_id', $u['telegram_id'])->exists()) {
                (new User)->forceFill([
                    'telegram_id' => $u['telegram_id'],
                    'name' => $u['name'],
                    'telegram_username' => $u['username'],
                    'role' => 'user',
                    'coins' => $u['coins'],
                    'joined_jalali' => $todayJalali,
                ])->save();
            }
        }

        /** @var MultiBotService $multiBot */
        $multiBot = app(MultiBotService::class);

        // 1. Primary Demo Bot (Sandbox — works in Live Browser Simulator without any Telegram token)
        $shopBot = ManagedBot::query()->where('username', 'hajicreator_shop_demo')->first();
        if (! $shopBot) {
            $res = $multiBot->createBot($owner, [
                'name' => 'استودیو و فروشگاه هوشمند دمو',
                'username' => 'hajicreator_shop_demo',
                'template_slug' => 'creator_pro',
                'is_sandbox' => true,
                'welcome_text' => "سلام {NAME} عزیز 👋\nبه <b>استودیو هوشمند حاجی‌کریتور</b> خوش آمدید!\n\nاین ربات در حالت <b>شبیه‌ساز لوکال (Sandbox)</b> اجرا می‌شود و بدون نیاز به توکن تلگرام می‌توانید تمام دکمه‌ها، منوهای تو در تو، گردونه سکه و بخش پشتیبانی را تست کنید.\n\n🪙 موجودی فعلی شما: <code>{COIN}</code> سکه",
            ]);
            $shopBot = $res['bot'] ?? null;
        }

        if ($shopBot) {
            $member = BotMember::query()->firstOrCreate(
                ['bot_id' => $shopBot->id, 'user_telegram_id' => 900001002],
                [
                    'name' => 'سارا رضایی',
                    'username' => 'sara_dev',
                    'role' => 'user',
                    'coins' => 180,
                    'referrals_count' => 4,
                ]
            );

            BotMember::query()->firstOrCreate(
                ['bot_id' => $shopBot->id, 'user_telegram_id' => 900001003],
                [
                    'name' => 'امیرحسین کریمی',
                    'username' => 'amir_rust',
                    'role' => 'admin',
                    'coins' => 640,
                    'referrals_count' => 9,
                ]
            );

            BotKvEntry::query()->firstOrCreate(
                ['bot_id' => $shopBot->id, 'scope' => 'global', 'key' => 'promo_banner', 'member_scope_key' => 0],
                [
                    'bot_member_id' => null,
                    'value' => 'نسخه ۱.۰ بتا حاجی کریتور (Rust + Laravel 13)',
                    'numeric_value' => 0,
                ]
            );

            if (! BotSupportMessage::query()->where('bot_id', $shopBot->id)->exists()) {
                BotSupportMessage::query()->create([
                    'bot_id' => $shopBot->id,
                    'bot_member_id' => $member->id,
                    'sender_role' => 'member',
                    'body' => 'سلام! امکان اتصال خوراک RSS و هوش مصنوعی Gemini به دکمه‌های منو وجود دارد؟',
                    'is_read' => false,
                ]);
            }
        }

        // 2. Secondary Demo Bot (Group Guard) + Marketplace Listing
        $guardBot = ManagedBot::query()->where('username', 'hajicreator_guard_demo')->first();
        if (! $guardBot) {
            $res = $multiBot->createBot($owner, [
                'name' => 'نگهبان ضداسپم گروه دمو',
                'username' => 'hajicreator_guard_demo',
                'template_slug' => 'group_guard',
                'is_sandbox' => true,
            ]);
            $guardBot = $res['bot'] ?? null;
        }

        if ($guardBot && ! BotListing::query()->where('bot_id', $guardBot->id)->exists()) {
            BotListing::query()->create([
                'seller_id' => $owner->id,
                'bot_id' => $guardBot->id,
                'title' => 'ربات آماده مدیریت و ضداسپم گروه + سیستم اخطار هوشمند',
                'description' => 'قالب کامل ضدلینک، ضدفوروارد، فیلتر کلمات و اخطار تا سکوت خودکار؛ آماده انتقال آنی در بازارچه.',
                'price_coins' => 350,
                'price_toman' => 0,
                'listing_type' => 'bot',
                'deal_type' => 'fixed',
                'status' => 'active',
            ]);
        }

        // 3. Public Archive Bundles (visible on / and /files)
        $catTools = Category::query()->where('slug', 'tools')->first();
        $catTutorials = Category::query()->where('slug', 'tutorials')->first();
        $catGeneral = Category::query()->where('slug', 'general')->first();

        $bundles = [
            [
                'code' => 'DEMO01',
                'title' => 'پکیج راهنمای استقرار Rust + Laravel با Docker Compose',
                'caption' => 'مجموعه نمونه فایل‌های پیکربندی Nginx، Caddy و Compose برای SQLite، MySQL 8.4 و PostgreSQL 16.',
                'category_id' => $catTools?->id,
                'downloads_count' => 148,
                'likes_count' => 34,
                'file_name' => 'hajicreator-deploy-guide.pdf',
                'file_size' => 1_842_000,
                'mime_type' => 'application/pdf',
            ],
            [
                'code' => 'DEMO02',
                'title' => 'آموزش طراحی درخت منوی تو در تو و قفل سکه در استودیو',
                'caption' => 'سناریوی آماده ساخت ربات فروشگاهی و پشتیبانی بدون کدنویسی همراه با شبیه‌ساز لایو.',
                'category_id' => $catTutorials?->id,
                'downloads_count' => 96,
                'likes_count' => 27,
                'file_name' => 'studio-blueprint-tutorial.zip',
                'file_size' => 4_250_000,
                'mime_type' => 'application/zip',
            ],
            [
                'code' => 'DEMO03',
                'title' => 'قالب‌های آماده پیام تلگرام و کپچای تصویری تم تیره',
                'caption' => 'مجموعه نمونه متغیرهای پویا ({NAME}، {COIN}، {GETDB_KEY}) برای شخصی‌سازی پیام‌های ربات.',
                'category_id' => $catGeneral?->id,
                'downloads_count' => 63,
                'likes_count' => 19,
                'file_name' => 'telegram-templates-pack.json',
                'file_size' => 128_500,
                'mime_type' => 'application/json',
            ],
        ];

        foreach ($bundles as $b) {
            if (! MediaBundle::query()->where('code', $b['code'])->exists()) {
                $bundle = new MediaBundle([
                    'code' => $b['code'],
                    'title' => $b['title'],
                    'caption' => $b['caption'],
                    'max_downloads' => 0,
                    'is_public' => true,
                    'is_active' => true,
                    'category_id' => $b['category_id'],
                    'uploaded_jalali' => $todayJalali,
                ]);
                $bundle->uploader_id = $owner->id;
                $bundle->downloads_count = $b['downloads_count'];
                $bundle->likes_count = $b['likes_count'];
                $bundle->save();

                MediaItem::query()->create([
                    'bundle_id' => $bundle->id,
                    'source' => 'telegram',
                    'type' => 'document',
                    'original_name' => $b['file_name'],
                    'file_size_bytes' => $b['file_size'],
                    'mime_type' => $b['mime_type'],
                    'sort_order' => 1,
                ]);
            }
        }

        // 4. 14-day Jalali daily statistics for Admin Dashboard chart
        $baseTotal = 120;
        $trend = [4, 7, 6, 11, 9, 14, 12, 18, 15, 22, 19, 25, 21, 28];
        for ($i = 13; $i >= 0; $i--) {
            $day = Carbon::now('Asia/Tehran')->subDays($i);
            $newUsers = $trend[13 - $i];
            $baseTotal += $newUsers;
            $jDate = $jalali->formatDate($day);

            DailyStat::query()->updateOrCreate(
                ['date_jalali' => $jDate],
                [
                    'date_gregorian' => $day->toDateString(),
                    'total_users' => $baseTotal,
                    'new_users' => $newUsers,
                    'total_downloads' => $newUsers * 6,
                    'unique_downloads' => $newUsers * 3,
                ]
            );
        }

        if ($this->command) {
            $this->command->info('HajiCreator local demo seeded cleanly!');
            $this->command->line('  Demo Login: '.self::DEMO_EMAIL.' / '.self::DEMO_PASSWORD);
            $this->command->line('  Studio URL: /studio  |  Admin URL: /admin  |  Marketplace: /marketplace');
        }
    }
}
