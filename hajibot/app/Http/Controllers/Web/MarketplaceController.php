<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\BotListing;
use App\Services\MultiBotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MarketplaceController extends Controller
{
    public function index(Request $request): View
    {
        $type = (string) $request->query('type', '');
        $deal = (string) $request->query('deal', '');
        $q = trim((string) $request->query('q', ''));

        $query = BotListing::query()
            ->active()
            ->with(['seller', 'bot', 'bundle'])
            ->orderByDesc('id');

        if (in_array($type, ['bot', 'bundle', 'template'], true)) {
            $query->where('listing_type', $type);
        }

        if (in_array($deal, ['coins', 'free', 'negotiable', 'barter'], true)) {
            $query->where('deal_type', $deal);
        }

        if ($q !== '') {
            $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $op = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($sub) use ($like, $op): void {
                $sub->whereRaw("title {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("description {$op} ? ESCAPE '!'", [$like]);
            });
        }

        return view('web.marketplace', [
            'listings' => $query->paginate(12)->withQueryString(),
            'templates' => MultiBotService::TEMPLATES,
        ]);
    }

    public function buy(Request $request, BotListing $listing, MultiBotService $multiBot): RedirectResponse
    {
        $res = $multiBot->purchaseListing($listing, $request->user());

        return back()->with($res['ok'] ? 'status' : 'error', $res['message']);
    }
}
