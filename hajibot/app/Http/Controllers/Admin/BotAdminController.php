<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ManagedBot;
use App\Services\MultiBotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BotAdminController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $query = ManagedBot::query()->with('owner')->withCount(['nodes', 'members', 'bundles'])->orderByDesc('id');

        if ($q !== '') {
            $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $op = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($sub) use ($like, $op): void {
                $sub->whereRaw("name {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("username {$op} ? ESCAPE '!'", [$like]);
            });
        }

        $bots = $query->paginate(20)->withQueryString();

        return view('admin.bots.index', compact('bots'));
    }

    public function toggle(ManagedBot $bot): RedirectResponse
    {
        $bot->is_active = ! $bot->is_active;
        $bot->save();

        return back()->with('status', $bot->is_active ? "ربات {$bot->name} فعال شد." : "ربات {$bot->name} متوقف شد.");
    }

    public function destroy(ManagedBot $bot, MultiBotService $multiBot): RedirectResponse
    {
        $multiBot->deleteWebhookBestEffort($bot);
        $bot->delete();

        return back()->with('status', 'ربات از پلتفرم حذف شد.');
    }
}
