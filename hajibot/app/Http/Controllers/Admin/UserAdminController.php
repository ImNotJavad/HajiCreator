<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CoinEconomyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class UserAdminController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $role = (string) $request->query('role', '');

        $query = User::query()->withCount(['downloads', 'tickets']);

        if ($q !== '') {
            $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $op = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($sub) use ($q, $like, $op): void {
                if (ctype_digit($q)) {
                    $sub->orWhere('telegram_id', (int) $q)->orWhere('id', (int) $q);
                }
                $sub->orWhereRaw("name {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("telegram_username {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("email {$op} ? ESCAPE '!'", [$like]);
            });
        }

        if (in_array($role, ['user', 'admin', 'owner'], true)) {
            $query->where('role', $role);
        }

        $users = $query->orderByDesc('id')->paginate(20)->withQueryString();

        return view('admin.users.index', [
            'users' => $users,
            'allPermissions' => User::ALL_PERMISSIONS,
        ]);
    }

    public function toggleBan(Request $request, User $user): RedirectResponse
    {
        abort_if($user->isOwner(), 403, 'امکان مسدود کردن مالک وجود ندارد.');
        abort_if(! $request->user()->isOwner() && $user->isAdmin(), 403, 'فقط مالک می‌تواند ادمین را مسدود کند.');

        $user->is_banned = ! $user->is_banned;
        if (! $user->is_banned) {
            $user->ban_until = null;
            $user->violations = 0;
        }
        $user->save();

        return back()->with('status', $user->is_banned ? 'کاربر مسدود شد.' : 'کاربر آزاد شد.');
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403, 'تغییر نقش فقط مخصوص مالک است.');
        abort_if($user->isOwner(), 403, 'نقش مالک از این بخش قابل تغییر نیست.');

        $data = $request->validate([
            'role' => ['required', 'in:user,admin'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['in:'.implode(',', User::ALL_PERMISSIONS)],
        ]);

        $user->role = $data['role'];
        $user->permissions = $data['role'] === 'admin'
            ? array_values(array_unique($data['permissions'] ?? []))
            : null;
        $user->save();

        return back()->with('status', "سطح دسترسی {$user->name} ذخیره شد.");
    }

    public function adjustEconomy(Request $request, User $user, CoinEconomyService $economy): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403, 'تنظیم سکه و اسلات ربات فقط مخصوص مالک است.');

        $data = $request->validate([
            'coin_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'bot_slots' => ['required', 'integer', 'min:0', 'max:100'],
        ]);

        $delta = (int) ($data['coin_delta'] ?? 0);
        if ($delta > 0) {
            $economy->credit($user, $delta, 'admin_adjust', 'تعدیل سکه توسط مالک سیستم');
        } elseif ($delta < 0) {
            $economy->debitUpTo($user, abs($delta), 'admin_adjust', 'کسر سکه توسط مالک سیستم');
        }

        User::query()->whereKey($user->id)->update(['bot_slots' => (int) $data['bot_slots']]);

        return back()->with('status', "کیف پول و سقف ربات {$user->name} بروز شد.");
    }
}
