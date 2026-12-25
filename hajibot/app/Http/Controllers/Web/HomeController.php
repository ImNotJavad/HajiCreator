<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AdBanner;
use App\Models\BotListing;
use App\Models\Category;
use App\Models\ManagedBot;
use App\Models\MediaBundle;
use App\Services\MultiBotService;
use App\Services\SettingService;
use App\Services\StatsService;
use App\Services\TelegramClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(Request $request, SettingService $settings, StatsService $stats, TelegramClient $tg): View
    {
        if ($request->filled('ref')) {
            $request->session()->put('ref_code', trim((string) $request->query('ref')));
        }

        $catalogEnabled = $settings->is('site_public_catalog');

        $topBundles = $catalogEnabled && $settings->is('top_active')
            ? MediaBundle::query()->publiclyVisible()->with(['category', 'items'])->withCount('items')
                ->orderByDesc('downloads_count')->limit(6)->get()
            : collect();

        $latestBundles = $catalogEnabled
            ? MediaBundle::query()->publiclyVisible()->with(['category', 'items'])->withCount('items')
                ->orderByDesc('id')->limit(8)->get()
            : collect();

        $categories = Category::query()
            ->withCount(['bundles' => fn ($q) => $q->where('is_active', true)->where('is_public', true)->whereNull('bot_id')])
            ->orderBy('sort_order')
            ->get();

        $featuredListings = BotListing::query()
            ->active()
            ->with(['seller', 'bot', 'bundle'])
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        $ad = $settings->is('ad_active', 'yes')
            ? AdBanner::query()->where('is_active', true)->whereIn('kind', ['text', 'web_banner'])->inRandomOrder()->first()
            : null;

        $homeSummary = app()->runningUnitTests()
            ? ['botsCount' => ManagedBot::query()->count(), 'stats' => $stats->summary()]
            : Cache::remember('hb.home.summary', now()->addSeconds(30), fn (): array => [
                'botsCount' => ManagedBot::query()->count(),
                'stats' => $stats->summary(),
            ]);

        return view('web.home', [
            'topBundles' => $topBundles,
            'latestBundles' => $latestBundles,
            'categories' => $categories,
            'featuredListings' => $featuredListings,
            'templates' => MultiBotService::TEMPLATES,
            'botsCount' => $homeSummary['botsCount'],
            'stats' => $homeSummary['stats'],
            'announcement' => (string) $settings->raw('site_announcement', ''),
            'botUsername' => $tg->botUsername(),
            'ad' => $ad,
            'catalogEnabled' => $catalogEnabled,
        ]);
    }

    public function catalog(Request $request, SettingService $settings): View
    {
        if (! $settings->is('site_public_catalog')) {
            return view('web.catalog', [
                'bundles' => MediaBundle::query()->whereRaw('1 = 0')->paginate(12),
                'categories' => Category::query()->orderBy('sort_order')->get(),
                'catalogDisabled' => true,
            ]);
        }

        $q = trim((string) $request->query('q', ''));
        $catSlug = trim((string) $request->query('category', ''));
        $type = trim((string) $request->query('type', ''));
        $sort = (string) $request->query('sort', 'latest');

        $query = MediaBundle::query()
            ->publiclyVisible()
            ->with(['category', 'items'])
            ->withCount('items');

        if ($q !== '') {
            $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $op = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($sub) use ($like, $op): void {
                $sub->whereRaw("code {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("title {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("caption {$op} ? ESCAPE '!'", [$like]);
            });
        }

        if ($catSlug !== '') {
            $query->whereHas('category', fn ($c) => $c->where('slug', $catSlug));
        }

        if (in_array($type, ['document', 'video', 'photo', 'audio', 'voice'], true)) {
            $query->whereHas('items', fn ($i) => $i->where('type', $type));
        }

        match ($sort) {
            'popular' => $query->orderByDesc('downloads_count')->orderByDesc('id'),
            'liked' => $query->orderByDesc('likes_count')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        $bundles = $query->paginate(12)->withQueryString();
        $categories = Category::query()->orderBy('sort_order')->get();

        return view('web.catalog', [
            'bundles' => $bundles,
            'categories' => $categories,
            'catalogDisabled' => false,
        ]);
    }
}
