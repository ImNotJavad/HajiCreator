<?php

$siteName = (string) env('HAJIBOT_SITE_NAME', env('APP_NAME', 'حاجی کریتور'));
$escapedSiteName = htmlspecialchars($siteName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

return [
    'bot' => [
        'token' => env('HAJIBOT_BOT_TOKEN', ''),
        'username' => ltrim((string) env('HAJIBOT_BOT_USERNAME', ''), '@'),
        'owner_id' => (int) env('HAJIBOT_OWNER_ID', 0),
        'admin_ids' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('HAJIBOT_ADMIN_IDS', ''))
        ))),
        'install_key' => (string) env('HAJIBOT_INSTALL_KEY', 'CHANGE-ME'),
        'webhook_secret' => env('HAJIBOT_WEBHOOK_SECRET'),
        'legacy_prefixes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('HAJIBOT_LEGACY_PREFIXES', 'GETFILE,dl_,get_'))
        ))) ?: ['GETFILE', 'dl_', 'get_'],
        'code_length' => (int) env('HAJIBOT_CODE_LENGTH', 6),
        'max_bundle_files' => (int) env('HAJIBOT_MAX_BUNDLE_FILES', 20),
        'send_batch' => (int) env('HAJIBOT_SEND_BATCH', 200),
        'expired_text' => env('HAJIBOT_EXPIRED_TEXT', '⏳ مهلت دسترسی به این رسانه به پایان رسیده است.'),
    ],

    'site' => [
        'name' => $siteName,
        'tagline' => env('HAJIBOT_SITE_TAGLINE', 'پلتفرم حرفه‌ای ربات‌ساز تلگرام بدون کدنویسی'),
        'web_upload_max_mb' => (int) env('HAJIBOT_WEB_UPLOAD_MAX_MB', 50),
        'allow_web_direct_download' => (bool) env('HAJIBOT_ALLOW_WEB_DIRECT_DOWNLOAD', true),
        'telegram_max_getfile_mb' => (int) env('HAJIBOT_TELEGRAM_MAX_GETFILE_MB', 20),
        'allow_telegram_proxy_download' => (bool) env('HAJIBOT_ALLOW_TELEGRAM_PROXY_DOWNLOAD', true),
    ],

    'backup' => [
        'enabled' => (bool) env('HAJIBOT_BACKUP_ENABLED', false),
        'path' => env('HAJIBOT_BACKUP_PATH', storage_path('app/backups')),
        'retention_days' => (int) env('HAJIBOT_BACKUP_RETENTION_DAYS', 14),
    ],

    'ai' => [
        'gemini_api_key' => (string) env('GEMINI_API_KEY', ''),
        'default_model' => (string) env('HAJIBOT_AI_MODEL', 'gemini-4-hydrogen'),
        'sandbox_mock' => (bool) env('HAJIBOT_AI_SANDBOX_MOCK', true),
    ],

    'gateway' => [
        'driver' => (string) env(
            'HAJIBOT_PAYMENT_DRIVER',
            in_array(strtolower((string) env('APP_ENV', 'production')), ['local', 'testing'], true) ? 'sandbox' : 'disabled'
        ),
        'zarinpal_merchant_id' => (string) env('ZARINPAL_MERCHANT_ID', ''),
        'zarinpal_sandbox' => (bool) env(
            'ZARINPAL_SANDBOX',
            in_array(strtolower((string) env('APP_ENV', 'production')), ['local', 'testing'], true)
        ),
    ],

    'engine' => [
        'url' => (string) env('HAJIBOT_ENGINE_URL', 'http://127.0.0.1:8088'),
        'secret' => (string) env('ENGINE_INTERNAL_SECRET', env('HAJIBOT_INSTALL_KEY', 'CHANGE-ME')),
        'timeout' => (int) env('HAJIBOT_ENGINE_TIMEOUT', 15),
        'notify_in_tests' => false,
    ],

    'defaults' => [
        'start_text' => (string) env(
            'HAJIBOT_DEFAULT_START_TEXT',
            "سلام {NAME} عزیز 👋\n\nبه ربات رسمی <b>{$escapedSiteName}</b> خوش آمدید.\nبرای دریافت فایل‌ها، بررسی ابزارها یا ارتباط با پشتیبانی از دکمه‌های زیر استفاده کنید."
        ),
        'caption' => '',
        'lefts' => (string) env(
            'HAJIBOT_DEFAULT_LEFTS_TEXT',
            "❗️ {NAME} عزیز، به نظر می‌رسد از کانال {CHANNEL} خارج شده‌اید.\nبرای ادامه دریافت فایل‌ها و استفاده از امکانات ربات، لطفاً مجدداً عضو شوید."
        ),
        'getfile' => '📥 دریافت فایل',
        'off_text' => (string) env(
            'HAJIBOT_DEFAULT_OFF_TEXT',
            '🛠 ربات موقتاً جهت به‌روزرسانی و ارتقا در دسترس نیست. لطفاً کمی بعد دوباره امتحان کنید.'
        ),
        'join_text' => (string) env(
            'HAJIBOT_DEFAULT_JOIN_TEXT',
            '🔐 برای ادامه و دریافت فایل‌ها، ابتدا در کانال‌های زیر عضو شوید و سپس دکمه «✅ عضو شدم» را لمس کنید.'
        ),
    ],
];
