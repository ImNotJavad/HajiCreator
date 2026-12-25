<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BotFlow;
use App\Models\MediaBundle;
use App\Services\BotBuilderService;
use App\Services\SettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BotBuilderController extends Controller
{
    private const RESERVED_COMMANDS = ['start', 'help', 'panel', 'stats', 'dl', 'get', 'weblogin'];

    public function index(SettingService $settings): View
    {
        $flows = BotFlow::query()->orderBy('sort_order')->orderBy('id')->get();
        $bundles = MediaBundle::query()->where('is_active', true)->whereNull('bot_id')->orderByDesc('id')->limit(30)->get(['id', 'code', 'title', 'caption']);
        $welcomeInline = json_decode((string) $settings->raw('welcome_inline_buttons', '[]'), true);
        if (! is_array($welcomeInline)) {
            $welcomeInline = [];
        }

        return view('admin.builder.index', [
            'flows' => $flows,
            'bundles' => $bundles,
            'settings' => $settings->all(),
            'welcomeInline' => $welcomeInline,
        ]);
    }

    public function updateConfig(Request $request, SettingService $settings): RedirectResponse
    {
        $data = $request->validate([
            'start_text' => ['required', 'string', 'max:4000'],
            'btn_top_label' => ['nullable', 'string', 'max:64'],
            'btn_contact_label' => ['nullable', 'string', 'max:64'],
            'btn_site_label' => ['nullable', 'string', 'max:64'],
            'top_active' => ['nullable', 'boolean'],
            'contact_active' => ['nullable', 'boolean'],
            'show_site_button' => ['nullable', 'boolean'],
            'fallback_text' => ['nullable', 'string', 'max:2000'],
            'channel_post_footer' => ['nullable', 'string', 'max:1000'],
            'welcome_inline_json' => ['nullable', 'string', 'max:8000'],
        ]);

        $inlineArr = [];
        if (! empty($data['welcome_inline_json'])) {
            $decoded = json_decode($data['welcome_inline_json'], true);
            if (! is_array($decoded)) {
                return back()->withErrors(['welcome_inline_json' => 'ساختار دکمه‌های شیشه‌ای معتبر نیست.'])->withInput();
            }
            $inlineArr = $this->sanitizeInlineButtons($decoded);
        }

        $settings->setMany([
            'start_text' => $data['start_text'],
            'btn_top_label' => trim((string) ($data['btn_top_label'] ?? '')) ?: '🌟 بیشترین دانلودی ها 🌟',
            'btn_contact_label' => trim((string) ($data['btn_contact_label'] ?? '')) ?: '💬 ارتباط با ما',
            'btn_site_label' => trim((string) ($data['btn_site_label'] ?? '')) ?: '🌐 ورود به وب‌سایت',
            'top_active' => $request->boolean('top_active') ? 'on' : 'off',
            'contact_active' => $request->boolean('contact_active') ? 'on' : 'off',
            'show_site_button' => $request->boolean('show_site_button') ? 'on' : 'off',
            'fallback_text' => trim((string) ($data['fallback_text'] ?? '')),
            'channel_post_footer' => trim((string) ($data['channel_post_footer'] ?? '')),
            'welcome_inline_buttons' => json_encode($inlineArr, JSON_UNESCAPED_UNICODE),
        ]);

        return back()->with('status', 'تنظیمات ساختار ربات، پیام شروع و دکمه‌ها ذخیره و بلافاصله فعال شد.');
    }

    public function storeFlow(Request $request): RedirectResponse
    {
        $validated = $this->validateFlow($request);

        BotFlow::query()->create($validated);

        return back()->with('status', "جریان «{$validated['name']}» به ربات اضافه شد.");
    }

    public function updateFlow(Request $request, BotFlow $flow): RedirectResponse
    {
        $validated = $this->validateFlow($request, $flow->id);
        $flow->update($validated);

        return back()->with('status', "جریان «{$flow->name}» ویرایش شد.");
    }

    public function toggleFlow(BotFlow $flow): RedirectResponse
    {
        $flow->is_active = ! $flow->is_active;
        $flow->save();

        return back()->with('status', $flow->is_active ? 'جریان فعال شد.' : 'جریان غیرفعال شد.');
    }

    public function destroyFlow(BotFlow $flow): RedirectResponse
    {
        $flow->delete();

        return back()->with('status', 'جریان ربات حذف شد.');
    }

    public function syncCommands(BotBuilderService $builder): RedirectResponse
    {
        $res = $builder->syncTelegramCommands();

        return back()->with(
            $res['ok'] ? 'status' : 'error',
            $res['ok']
                ? 'منوی دستورات تلگرام ('.count($res['commands']).' دستور) با موفقیت در سرور تلگرام همگام‌سازی شد.'
                : 'همگام‌سازی منوی دستورات ناموفق بود: '.$res['description']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFlow(Request $request, ?int $ignoreId = null): array
    {
        $type = (string) $request->input('trigger_type', 'button');
        $rawTrigger = trim((string) $request->input('trigger_value', ''));
        if ($type === 'command') {
            $rawTrigger = strtolower(ltrim($rawTrigger, '/'));
            $request->merge(['trigger_value' => $rawTrigger]);
        }

        $uniqueRule = Rule::unique('bot_flows', 'trigger_value')
            ->where(fn ($q) => $q->where('trigger_type', $type));
        if ($ignoreId !== null) {
            $uniqueRule->ignore($ignoreId);
        }

        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'trigger_type' => ['required', 'in:command,button,keyword'],
            'trigger_value' => ['required', 'string', 'max:120', $uniqueRule],
            'response_text' => ['required', 'string', 'max:4000'],
            'inline_buttons_json' => ['nullable', 'string', 'max:6000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
        if ($type === 'command') {
            $rules['trigger_value'][] = 'regex:/^[a-z0-9_]{1,32}$/';
            $rules['trigger_value'][] = Rule::notIn(self::RESERVED_COMMANDS);
        } elseif ($type === 'button') {
            $rules['trigger_value'][] = Rule::notIn(['🔙 بازگشت', '🔙', '🔄 منوی اصلی', '✅ مشاهده کردم']);
        }

        $data = $request->validate($rules, [
            'trigger_value.not_in' => 'دستورات پایه ربات (start/help/panel/stats/dl/get/weblogin) قابل بازنویسی نیستند.',
            'trigger_value.regex' => 'نام دستور باید فقط حروف انگلیسی کوچک، عدد و خط زیر (_) باشد.',
        ]);

        $inlineButtons = [];
        if (! empty($data['inline_buttons_json'])) {
            $decoded = json_decode($data['inline_buttons_json'], true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    'inline_buttons_json' => 'ساختار JSON دکمه‌های شیشه‌ای معتبر نیست.',
                ]);
            }
            $inlineButtons = $this->sanitizeInlineButtons($decoded);
        }

        return [
            'name' => $data['name'],
            'trigger_type' => $data['trigger_type'],
            'trigger_value' => $data['trigger_value'],
            'response_text' => $data['response_text'],
            'inline_buttons' => $inlineButtons,
            'show_in_main_menu' => $type === 'button' && $request->boolean('show_in_main_menu'),
            'show_in_bot_commands' => $type === 'command' && $request->boolean('show_in_bot_commands'),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active'),
        ];
    }

    /**
     * @param  array<int, mixed>  $buttons
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeInlineButtons(array $buttons): array
    {
        $clean = [];
        foreach (array_slice($buttons, 0, 20) as $btn) {
            if (! is_array($btn)) {
                continue;
            }
            $text = trim((string) ($btn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $type = (string) ($btn['type'] ?? 'url');
            if (! in_array($type, ['url', 'site', 'bundle', 'flow', 'callback'], true)) {
                $type = 'url';
            }
            $value = trim((string) ($btn['value'] ?? ''));
            if ($type === 'url' && ! preg_match('#^(https?://|tg://)#i', $value)) {
                continue;
            }
            $clean[] = [
                'text' => mb_substr($text, 0, 64),
                'type' => $type,
                'value' => mb_substr($value, 0, 500),
                'row' => max(0, min(20, (int) ($btn['row'] ?? 0))),
            ];
        }

        return $clean;
    }
}
