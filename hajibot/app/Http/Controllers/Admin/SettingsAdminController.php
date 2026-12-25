<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RustEngineClient;
use App\Services\SettingService;
use App\Services\StatsService;
use App\Services\TelegramClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;

class SettingsAdminController extends Controller
{
    public function index(SettingService $settings, TelegramClient $tg): View
    {
        return view('admin.settings.index', [
            'settings' => $settings->all(),
            'webhookInfo' => app()->runningUnitTests() ? null : $tg->getWebhookInfo(),
            'webhookUrlDefault' => route('bot.webhook'),
            'webhookSecretConfigured' => TelegramClient::webhookSecret() !== '',
        ]);
    }

    public function update(Request $request, SettingService $settings): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:on,off'],
            'start_text' => ['nullable', 'string', 'max:4000'],
            'caption' => ['nullable', 'string', 'max:2000'],
            'caption_mode' => ['required', 'in:off,all,nocaption'],
            'count_caption' => ['nullable', 'boolean'],
            'lefts' => ['nullable', 'string', 'max:2000'],
            'left_active' => ['nullable', 'boolean'],
            'getfile' => ['nullable', 'string', 'max:120'],
            'off_text' => ['nullable', 'string', 'max:2000'],
            'join_text' => ['nullable', 'string', 'max:2000'],
            'del_mode' => ['required', 'in:off,delete,edit'],
            'del_time' => ['required', 'integer', 'min:1', 'max:86400'],
            'like_active' => ['nullable', 'boolean'],
            'shortlink' => ['nullable', 'boolean'],
            'top_active' => ['nullable', 'boolean'],
            'top_limit' => ['required', 'integer', 'min:1', 'max:100'],
            'contact_active' => ['nullable', 'boolean'],
            'album' => ['nullable', 'boolean'],
            'antispam' => ['nullable', 'boolean'],
            'antispam_time' => ['required', 'integer', 'min:1', 'max:300'],
            'antispam_ban' => ['required', 'integer', 'min:0', 'max:10080'],
            'inline_search' => ['nullable', 'boolean'],
            'max_upload_mb' => ['required', 'integer', 'min:0', 'max:2048'],
            'site_public_catalog' => ['nullable', 'boolean'],
            'site_announcement' => ['nullable', 'string', 'max:1000'],
        ]);

        $pairs = [
            'start_text' => $data['start_text'] ?? '',
            'caption' => $data['caption'] ?? '',
            'caption_mode' => $data['caption_mode'],
            'count_caption' => $request->boolean('count_caption') ? 'on' : 'off',
            'lefts' => $data['lefts'] ?? '',
            'left_active' => $request->boolean('left_active') ? 'on' : 'off',
            'getfile' => $data['getfile'] ?? (string) config('hajibot.defaults.getfile', '📥 دریافت فایل'),
            'off_text' => $data['off_text'] ?? '',
            'join_text' => ($data['join_text'] ?? '') !== '' ? $data['join_text'] : null,
            'del_mode' => $data['del_mode'],
            'del_time' => (string) $data['del_time'],
            'like_active' => $request->boolean('like_active') ? 'on' : 'off',
            'shortlink' => $request->boolean('shortlink') ? 'on' : 'off',
            'top_active' => $request->boolean('top_active') ? 'on' : 'off',
            'top_limit' => (string) $data['top_limit'],
            'contact_active' => $request->boolean('contact_active') ? 'on' : 'off',
            'album' => $request->boolean('album') ? 'on' : 'off',
            'antispam' => $request->boolean('antispam') ? 'on' : 'off',
            'antispam_time' => (string) $data['antispam_time'],
            'antispam_ban' => (string) $data['antispam_ban'],
            'inline_search' => $request->boolean('inline_search') ? 'on' : 'off',
            'max_upload_mb' => (string) $data['max_upload_mb'],
            'site_public_catalog' => $request->boolean('site_public_catalog') ? 'on' : 'off',
            'site_announcement' => $data['site_announcement'] ?? '',
        ];

        if ($request->user()->isOwner() && isset($data['status'])) {
            $pairs['status'] = $data['status'];
        }

        $settings->setMany($pairs);

        return back()->with('status', 'تمام تنظیمات با موفقیت ذخیره شدند.');
    }

    public function webhookAction(Request $request, TelegramClient $tg): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403, 'تنظیم وب‌هوک مخصوص مالک است.');

        $data = $request->validate([
            'action' => ['required', 'in:set,delete'],
            'url' => ['nullable', 'url', 'max:500'],
        ]);

        if ($data['action'] === 'delete') {
            $res = $tg->call('deleteWebhook');

            return back()->with($res && ! empty($res['ok']) ? 'status' : 'error', $res && ! empty($res['ok']) ? 'وب‌هوک حذف شد.' : 'حذف وب‌هوک ناموفق بود.');
        }

        $url = trim((string) ($data['url'] ?: route('bot.webhook')));
        if (stripos($url, 'https://') !== 0) {
            return back()->withErrors(['url' => 'آدرس وب‌هوک تلگرام حتما باید با https:// شروع شود.']);
        }

        $params = [
            'url' => $url,
            'allowed_updates' => ['message', 'edited_message', 'callback_query', 'inline_query', 'chat_member', 'my_chat_member'],
            'drop_pending_updates' => false,
        ];
        $secret = TelegramClient::webhookSecret();
        if ($secret !== '') {
            $params['secret_token'] = $secret;
        }

        $res = $tg->call('setWebhook', $params);

        return back()->with(
            $res && ! empty($res['ok']) ? 'status' : 'error',
            $res && ! empty($res['ok']) ? "وب‌هوک روی {$url} ست شد." : 'خطا در ست وب‌هوک: '.($res['description'] ?? 'نامشخص')
        );
    }

    public function runMaintenance(Request $request, RustEngineClient $engine, StatsService $stats): RedirectResponse
    {
        $task = (string) $request->input('task', 'stats');
        if ($task === 'backup') {
            abort_unless($request->user()->isOwner(), 403);
            $exitCode = Artisan::call('hajibot:backup', ['--force' => true]);
            $output = trim(Artisan::output());
            if ($exitCode !== 0) {
                return back()->with('error', 'پشتیبان‌گیری ناموفق بود: '.($output !== '' ? $output : 'خطای نامشخص'));
            }

            return back()->with('status', 'پشتیبان‌گیری انجام شد: '.$output);
        }

        if (in_array($task, ['deletions', 'expire-locks'], true)) {
            $res = $engine->runMaintenance($task);

            return back()->with(
                ! empty($res['ok']) ? 'status' : 'error',
                ! empty($res['ok']) ? "عملیات {$task} در موتور Rust اجرا شد." : 'موتور Rust در دسترس نیست.'
            );
        }

        $res = $engine->runMaintenance('daily-stats');
        if (! empty($res['ok'])) {
            $dateJalali = (string) ($res['date_jalali'] ?? '');

            return back()->with('status', "آمار امروز توسط موتور Rust ثبت شد ({$dateJalali}).");
        }

        $row = $stats->snapshotToday();

        return back()->with('status', "آمار امروز ثبت شد ({$row->date_jalali}: {$row->total_users} کاربر).");
    }
}
