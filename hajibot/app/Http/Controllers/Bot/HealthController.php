<?php

namespace App\Http\Controllers\Bot;

use App\Http\Controllers\Controller;
use App\Services\RustEngineClient;
use App\Services\SettingService;
use App\Services\StatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HealthController extends Controller
{
    public function show(
        Request $request,
        StatsService $stats,
        SettingService $settings,
        RustEngineClient $engine
    ): JsonResponse {
        $expected = (string) config('hajibot.bot.install_key', 'CHANGE-ME');
        $key = (string) ($request->header('X-Health-Key')
            ?: $request->bearerToken()
            ?: $request->query('key', ''));

        if ($expected === '' || (! app()->environment('local', 'testing') && str_starts_with(strtoupper($expected), 'CHANGE-ME'))) {
            return response()->json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        if ($key === '' || ! hash_equals($expected, $key)) {
            return response()->json(['ok' => false, 'error' => 'forbidden'], 403);
        }

        try {
            DB::connection()->getPdo();
            $dbDriver = DB::connection()->getDriverName();
        } catch (\Throwable) {
            return response()->json(['ok' => false, 'error' => 'db_unavailable'], 503);
        }

        return response()->json([
            'ok' => true,
            'architecture' => 'hybrid-rust-laravel',
            'framework' => 'Laravel '.app()->version(),
            'php' => PHP_VERSION,
            'db' => $dbDriver,
            'rust_engine' => $engine->metrics(),
            'cron' => [
                'sender_last' => $settings->int('last_cron_sender', 0),
                'cleaner_last' => $settings->int('last_cron_cleaner', 0),
            ],
            'counts' => $stats->summary(),
        ]);
    }
}
