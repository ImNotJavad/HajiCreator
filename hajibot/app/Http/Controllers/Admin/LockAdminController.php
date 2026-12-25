<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LockChannel;
use App\Services\SettingService;
use App\Services\TelegramClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LockAdminController extends Controller
{
    public function index(SettingService $settings): View
    {
        $locks = LockChannel::query()->whereNull('bot_id')->orderBy('kind')->orderBy('id')->get();

        return view('admin.locks.index', [
            'locks' => $locks,
            'mediaChannel' => (string) $settings->raw('media_channel', ''),
            'seenActive' => $settings->is('seen_active'),
            'seenTime' => $settings->int('seen_time', 60),
        ]);
    }

    public function store(Request $request, TelegramClient $tg): RedirectResponse
    {
        $data = $request->validate([
            'channel_identifier' => ['required', 'string', 'max:120'],
            'kind' => ['required', 'in:public,private,temp,seen'],
            'title' => ['nullable', 'string', 'max:200'],
            'invite_link' => ['nullable', 'url:http,https', 'max:500'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:43200'],
            'verify_bot_admin' => ['nullable', 'boolean'],
        ]);

        $identifier = trim($data['channel_identifier']);
        if ($data['kind'] === 'private' && ctype_digit(ltrim($identifier, '-'))) {
            $identifier = str_starts_with($identifier, '-100') ? $identifier : ('-100'.ltrim($identifier, '-'));
        }

        if ($request->boolean('verify_bot_admin')) {
            $checkId = str_starts_with($identifier, '@')
                ? $identifier
                : (preg_match('/^-?\d+$/', $identifier)
                    ? (str_starts_with($identifier, '-100') ? $identifier : '-100'.ltrim($identifier, '-'))
                    : '@'.$identifier);
            if (! $tg->botIsAdminOf($checkId)) {
                return back()->withErrors(['channel_identifier' => "ربات در کانال {$checkId} ادمین نیست."])->withInput();
            }
        }

        if ($data['kind'] === 'seen') {
            LockChannel::query()->whereNull('bot_id')->where('kind', 'seen')->delete();
        }

        LockChannel::query()->create([
            'bot_id' => null,
            'channel_identifier' => $identifier,
            'title' => $data['title'] ?? null,
            'invite_link' => $data['invite_link'] ?? null,
            'kind' => $data['kind'],
            'is_active' => true,
            'expires_at' => $data['kind'] === 'temp' ? now()->addMinutes((int) ($data['minutes'] ?? 60)) : null,
        ]);

        return back()->with('status', 'قفل کانال ثبت شد.');
    }

    public function toggle(LockChannel $lock): RedirectResponse
    {
        abort_if($lock->bot_id !== null, 403);
        $lock->is_active = ! $lock->is_active;
        $lock->save();

        return back()->with('status', 'وضعیت قفل تغییر کرد.');
    }

    public function destroy(LockChannel $lock): RedirectResponse
    {
        abort_if($lock->bot_id !== null, 403);
        $lock->delete();

        return back()->with('status', 'قفل کانال حذف شد.');
    }

    public function updateChannelsSettings(Request $request, SettingService $settings): RedirectResponse
    {
        $data = $request->validate([
            'media_channel' => ['nullable', 'string', 'max:100'],
            'seen_active' => ['nullable', 'boolean'],
            'seen_time' => ['required', 'integer', 'min:10', 'max:3600'],
        ]);

        $settings->setMany([
            'media_channel' => ($data['media_channel'] ?? '') !== '' ? trim((string) $data['media_channel']) : null,
            'seen_active' => $request->boolean('seen_active') ? 'on' : 'off',
            'seen_time' => (string) $data['seen_time'],
        ]);

        return back()->with('status', 'تنظیمات چنل رسانه و قفل سین ذخیره شد.');
    }
}
