<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\DailyStat;
use App\Models\MediaBundle;
use App\Models\MediaDownload;
use App\Models\MediaItem;
use App\Models\Ticket;
use App\Models\User;

class StatsService
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly JalaliDate $jalali,
    ) {}

    /**
     * Multi-DB portable summary statistics (SQLite, MySQL 8.4, PostgreSQL 16).
     *
     * @return array<string, int|string>
     */
    public function summary(): array
    {
        $today = $this->jalali->today();

        $usersTotal = User::query()->count();
        $usersBanned = User::query()->where('is_banned', true)->count();
        $adminsTotal = User::query()->whereIn('role', ['admin', 'owner'])->count();
        $todayUsers = User::query()->where('joined_jalali', $today)->count();

        // Strictly isolate Master Bot bundle metrics (`bot_id IS NULL`)
        $bundlesTotal = MediaBundle::query()->whereNull('bot_id')->count();
        $downloadsTotal = (int) MediaBundle::query()->whereNull('bot_id')->sum('downloads_count');
        $withPassword = MediaBundle::query()
            ->whereNull('bot_id')
            ->whereNotNull('password')
            ->where('password', '!=', '')
            ->count();

        $totalItems = MediaItem::query()
            ->whereHas('bundle', fn ($q) => $q->whereNull('bot_id'))
            ->count();
        $uniqueDownloads = MediaDownload::query()
            ->whereHas('bundle', fn ($q) => $q->whereNull('bot_id'))
            ->count();
        $openTickets = Ticket::query()->where('status', 'open')->count();
        $activeBroadcasts = Broadcast::query()->whereIn('status', ['pending', 'running'])->count();

        // Sum ONLY the latest 7 daily_stats rows (SQL `SUM(...) LIMIT 7` sums all-time!)
        $weekNewUsers = (int) DailyStat::query()
            ->orderByDesc('date_gregorian')
            ->limit(7)
            ->pluck('new_users')
            ->sum();

        return [
            'users_total' => $usersTotal,
            'users_banned' => $usersBanned,
            'admins_total' => $adminsTotal,
            'today_users' => $todayUsers,
            'week_new_users' => $weekNewUsers,
            'bundles_total' => $bundlesTotal,
            'items_total' => $totalItems,
            'downloads_total' => $downloadsTotal,
            'unique_downloads' => $uniqueDownloads,
            'with_password' => $withPassword,
            'tickets_open' => $openTickets,
            'active_broadcasts' => $activeBroadcasts,
            'blocked_last' => $this->settings->int('blocked', 0),
        ];
    }

    public function formattedTelegramStats(): string
    {
        $s = $this->summary();
        $n = fn (int|string $v): string => number_format((int) $v);

        $text = "📊 <b>گزارش وضعیت و آمار ربات</b>\n\n".
            "👥 <b>کل کاربران:</b> <code>{$n($s['users_total'])}</code>\n".
            "🆕 <b>عضویت امروز:</b> <code>{$n($s['today_users'])}</code>\n".
            "📈 <b>رشد ۷ روز اخیر:</b> <code>{$n($s['week_new_users'])}</code>\n".
            "🛡 <b>مدیران فعال:</b> <code>{$n($s['admins_total'])}</code>\n".
            "🚫 <b>کاربران مسدود:</b> <code>{$n($s['users_banned'])}</code>\n".
            "📭 <b>بلاک در آخرین همگانی:</b> <code>{$n($s['blocked_last'])}</code>\n\n".
            "📁 <b>فایل‌ها و بسته‌ها:</b> <code>{$n($s['items_total'])}</code> (در <code>{$n($s['bundles_total'])}</code> بسته)\n".
            "📥 <b>مجموع دانلودها:</b> <code>{$n($s['downloads_total'])}</code>\n".
            "👤 <b>دانلودهای یکتا:</b> <code>{$n($s['unique_downloads'])}</code>\n".
            "🔑 <b>بسته‌های رمزدار:</b> <code>{$n($s['with_password'])}</code>";

        if ((int) $s['tickets_open'] > 0) {
            $text .= "\n🎫 <b>تیکت‌های باز:</b> <code>{$n($s['tickets_open'])}</code>";
        }
        if ((int) $s['active_broadcasts'] > 0) {
            $text .= "\n📣 <b>ارسال همگانی در صف:</b> <code>{$n($s['active_broadcasts'])}</code>";
        }

        return $text;
    }

    public function snapshotToday(): DailyStat
    {
        $todayJalali = $this->jalali->today();
        $todayGreg = $this->jalali->now()->toDateString();

        $totalUsers = User::query()->count();
        $newUsers = User::query()->where('joined_jalali', $todayJalali)->count();
        $totalDownloads = (int) MediaBundle::query()->whereNull('bot_id')->sum('downloads_count');
        $uniqueDownloads = MediaDownload::query()
            ->whereHas('bundle', fn ($q) => $q->whereNull('bot_id'))
            ->count();

        $stat = DailyStat::query()->updateOrCreate(
            ['date_jalali' => $todayJalali],
            [
                'date_gregorian' => $todayGreg,
                'total_users' => $totalUsers,
                'new_users' => $newUsers,
                'total_downloads' => $totalDownloads,
                'unique_downloads' => $uniqueDownloads,
            ]
        );

        $this->settings->set('last_stat_day', $todayJalali);

        return $stat;
    }
}
