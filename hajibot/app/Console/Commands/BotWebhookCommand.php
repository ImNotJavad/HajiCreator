<?php

namespace App\Console\Commands;

use App\Services\TelegramClient;
use Illuminate\Console\Command;

class BotWebhookCommand extends Command
{
    protected $signature = 'hajibot:webhook {action=info : set | info | delete} {url? : HTTPS webhook URL (defaults to route bot.webhook)}';

    protected $description = 'تنظیم، مشاهده وضعیت یا حذف وب‌هوک تلگرام با secret token خودکار';

    public function handle(TelegramClient $tg): int
    {
        $action = (string) $this->argument('action');
        $secret = TelegramClient::webhookSecret();

        if ($action === 'set') {
            $url = trim((string) ($this->argument('url') ?: route('bot.webhook')));
            if (! filter_var($url, FILTER_VALIDATE_URL) || stripos($url, 'https://') !== 0) {
                $this->error('❌ آدرس وب‌هوک باید معتبر و با https:// باشد: '.$url);

                return self::FAILURE;
            }
            $params = [
                'url' => $url,
                'allowed_updates' => ['message', 'edited_message', 'callback_query', 'inline_query', 'chat_member', 'my_chat_member'],
                'drop_pending_updates' => false,
            ];
            if ($secret !== '') {
                $params['secret_token'] = $secret;
            }
            $res = $tg->call('setWebhook', $params);
            if ($res && ! empty($res['ok'])) {
                $this->info("✅ وب‌هوک با موفقیت تنظیم شد: {$url}");

                return self::SUCCESS;
            }
            $this->error('❌ خطا: '.($res['description'] ?? 'عدم پاسخ تلگرام'));

            return self::FAILURE;
        }

        if ($action === 'delete') {
            $res = $tg->call('deleteWebhook');
            if ($res && ! empty($res['ok'])) {
                $this->info('✅ وب‌هوک حذف شد.');

                return self::SUCCESS;
            }
            $this->error('❌ خطا در حذف وب‌هوک.');

            return self::FAILURE;
        }

        $info = $tg->getWebhookInfo();
        if (! $info) {
            $this->error('❌ دریافت وضعیت وب‌هوک ناموفق بود (توکن را بررسی کنید).');

            return self::FAILURE;
        }
        $this->line('URL: '.($info['url'] ?? '(unset)'));
        $this->line('Pending updates: '.($info['pending_update_count'] ?? 0));
        $this->line('Last error: '.($info['last_error_message'] ?? 'none'));

        return self::SUCCESS;
    }
}
