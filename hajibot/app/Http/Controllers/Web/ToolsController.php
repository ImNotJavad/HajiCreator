<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DailyStat;
use App\Models\ManagedBot;
use App\Services\ExternalFeedService;
use App\Services\VisualMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class ToolsController extends Controller
{
    public function index(Request $request, ExternalFeedService $feeds): View
    {
        $meliResult = null;
        $fontResults = null;
        $finglishResult = null;
        $searchResult = null;

        if ($request->filled('meli')) {
            $meliResult = $feeds->validateMeliCode((string) $request->query('meli'));
        }
        if ($request->filled('font_text')) {
            $fontResults = $feeds->stylizeFont((string) $request->query('font_text'));
        }
        if ($request->filled('finglish')) {
            $finglishResult = $feeds->finglishToPersian((string) $request->query('finglish'));
        }
        if ($request->filled('channel') && $request->filled('q')) {
            $rlKey = 'tools-ch-search:'.($request->ip() ?: 'anon');
            if (RateLimiter::tooManyAttempts($rlKey, 15)) {
                $searchResult = [
                    'ok' => false,
                    'count' => 0,
                    'results' => [],
                    'error' => 'تعداد درخواست‌های جستجو بیش از حد مجاز است. لطفاً یک دقیقه صبر کنید.',
                ];
            } else {
                RateLimiter::hit($rlKey, 60);
                $searchResult = $feeds->searchTelegramChannel((string) $request->query('channel'), (string) $request->query('q'));
            }
        }

        return view('web.tools', [
            'eid' => $feeds->eidCountdown(),
            'meliResult' => $meliResult,
            'fontResults' => $fontResults,
            'finglishResult' => $finglishResult,
            'searchResult' => $searchResult,
            'captchaSeed' => substr(strtoupper(bin2hex(random_bytes(3))), 0, 5),
        ]);
    }

    public function captchaPng(Request $request, VisualMediaService $visual): Response
    {
        $rawCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->query('cap', '')) ?? '');
        $code = $rawCode !== '' ? substr($rawCode, 0, 8) : $visual->generateCaptchaCode();
        $style = (int) $request->query('style', 1) === 2 ? 2 : 1;

        return response($visual->renderCaptchaPng($code, $style), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function chartPng(Request $request, VisualMediaService $visual): Response
    {
        $values = [];
        $title = 'PLATFORM STATS';
        $isPrivateBotChart = false;

        if ($request->filled('bot_id')) {
            $isPrivateBotChart = true;
            $bot = ManagedBot::query()->find((int) $request->query('bot_id'));
            $user = $request->user();
            if ($bot && $user && ($bot->owner_id === $user->id || $user->isOwner())) {
                $values = [
                    'MEM' => $bot->members()->count(),
                    'NOD' => $bot->nodes()->count(),
                    'COIN' => (int) $bot->members()->sum('coins'),
                    'REF' => (int) $bot->members()->sum('referrals_count'),
                ];
                $title = 'BOT '.strtoupper($bot->username ?: (string) $bot->id);
            }
        } elseif (is_array($request->query('dayamar'))) {
            foreach (array_slice($request->query('dayamar'), 0, 12, true) as $k => $v) {
                $values[(string) $k] = max(0, (int) $v);
            }
            $title = 'CUSTOM SERIES';
        }

        if ($values === []) {
            $stats = DailyStat::query()->orderByDesc('date_gregorian')->limit(7)->get()->reverse();
            foreach ($stats as $row) {
                $values[(string) $row->date_jalali] = (int) $row->total_downloads + (int) $row->new_users;
            }
        }

        if ($values === []) {
            $values = ['BOTS' => ManagedBot::query()->count(), 'ACTIVE' => ManagedBot::query()->where('is_active', true)->count()];
        }

        return response($visual->renderBarChartPng($values, $title), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => $isPrivateBotChart ? 'private, max-age=60' : 'public, max-age=60',
        ]);
    }

    public function channelSearch(Request $request, ExternalFeedService $feeds): Response|JsonResponse
    {
        $channel = (string) ($request->input('username') ?? $request->input('channel') ?? '');
        $query = (string) ($request->input('search') ?? $request->input('q') ?? '');
        $format = strtolower((string) $request->input('type', $request->input('format', 'json')));

        $res = $feeds->searchTelegramChannel($channel, $query);

        if ($format === 'xml') {
            $xml = new \SimpleXMLElement('<rootTag/>');
            $xml->addChild('ok', $res['ok'] ? 'true' : 'false');
            $xml->addChild('count_result', (string) $res['count']);
            $itemsNode = $xml->addChild('result');
            foreach ($res['results'] as $item) {
                $entry = $itemsNode->addChild('item');
                $entry->addChild('channel', htmlspecialchars($item['channel'], ENT_XML1, 'UTF-8'));
                $entry->addChild('message_id', htmlspecialchars($item['message_id'], ENT_XML1, 'UTF-8'));
                $entry->addChild('date', htmlspecialchars($item['date'], ENT_XML1, 'UTF-8'));
                $entry->addChild('url', htmlspecialchars($item['url'], ENT_XML1, 'UTF-8'));
            }

            return response($xml->asXML() ?: '<rootTag/>', 200, ['Content-Type' => 'application/xml; charset=utf-8']);
        }

        return response()->json([
            'ok' => $res['ok'],
            'count_result' => $res['count'],
            'result' => $res['results'],
            'error' => $res['error'] ?? null,
        ]);
    }
}
