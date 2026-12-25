<?php

namespace App\Services;

use App\Models\BotFlow;

class BotBuilderService
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly TelegramClient $tg,
    ) {}

    public function topLabel(): string
    {
        $val = trim((string) $this->settings->get('btn_top_label', '🌟 بیشترین دانلودی ها 🌟'));

        return $val !== '' ? $val : '🌟 بیشترین دانلودی ها 🌟';
    }

    public function contactLabel(): string
    {
        $val = trim((string) $this->settings->get('btn_contact_label', '💬 ارتباط با ما'));

        return $val !== '' ? $val : '💬 ارتباط با ما';
    }

    public function siteLabel(): string
    {
        $val = trim((string) $this->settings->get('btn_site_label', '🌐 ورود به وب‌سایت'));

        return $val !== '' ? $val : '🌐 ورود به وب‌سایت';
    }

    /**
     * ساخت و همگام‌سازی لیست دستورات ربات با Telegram setMyCommands.
     *
     * @return array{ok: bool, commands: array<int, array{command: string, description: string}>, description: string}
     */
    public function syncTelegramCommands(): array
    {
        $commands = [
            ['command' => 'start', 'description' => 'شروع و منوی اصلی ربات'],
            ['command' => 'help', 'description' => 'راهنما و فهرست دستورات'],
            ['command' => 'weblogin', 'description' => 'دریافت کد ورود به وب‌سایت'],
        ];

        $custom = BotFlow::activeCached()
            ->where('trigger_type', 'command')
            ->where('show_in_bot_commands', true);

        foreach ($custom as $flow) {
            $cmd = $flow->normalizedCommand();
            if ($cmd !== '' && preg_match('/^[a-z0-9_]{1,32}$/', $cmd)) {
                $commands[] = [
                    'command' => $cmd,
                    'description' => mb_substr(trim($flow->name) ?: 'دستور ربات', 0, 200),
                ];
            }
        }

        $res = $this->tg->setMyCommands($commands);

        return [
            'ok' => (bool) ($res && ! empty($res['ok'])),
            'commands' => $commands,
            'description' => (string) ($res['description'] ?? ($res ? 'ok' : 'خطا در اتصال به تلگرام یا تنظیم‌نشدن توکن')),
        ];
    }
}
