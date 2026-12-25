<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Broadcast;
use App\Models\DailyStat;
use App\Models\MediaBundle;
use App\Models\Ticket;
use App\Services\RustEngineClient;
use App\Services\SettingService;
use App\Services\StatsService;
use App\Services\TelegramClient;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(
        StatsService $stats,
        SettingService $settings,
        TelegramClient $tg,
        RustEngineClient $engine
    ): View {
        $summary = $stats->summary();
        $chartRows = DailyStat::query()->orderByDesc('date_gregorian')->limit(14)->get()->reverse()->values();
        $recentTickets = Ticket::query()->with('user')->where('status', 'open')->orderByDesc('id')->limit(5)->get();
        $recentBroadcasts = Broadcast::query()->orderByDesc('id')->limit(5)->get();
        $topBundles = MediaBundle::query()->whereNull('bot_id')->orderByDesc('downloads_count')->limit(5)->get();

        $webhookInfo = app()->runningUnitTests() ? null : $tg->getWebhookInfo();

        return view('admin.dashboard', [
            'summary' => $summary,
            'chartRows' => $chartRows,
            'recentTickets' => $recentTickets,
            'recentBroadcasts' => $recentBroadcasts,
            'topBundles' => $topBundles,
            'botStatus' => (string) $settings->raw('status', 'on'),
            'webhookInfo' => $webhookInfo,
            'rustEngine' => $engine->metrics(),
            'lastCronSender' => $settings->int('last_cron_sender', 0),
            'lastCronCleaner' => $settings->int('last_cron_cleaner', 0),
        ]);
    }
}
