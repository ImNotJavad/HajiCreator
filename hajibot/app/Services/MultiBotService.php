<?php

namespace App\Services;

use App\Models\BotKvEntry;
use App\Models\BotListing;
use App\Models\BotMember;
use App\Models\BotNode;
use App\Models\BotTextRule;
use App\Models\CoinTransaction;
use App\Models\ManagedBot;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MultiBotService
{
    public const BOT_SLOT_EXTRA_COST = 40;

    public const MAX_BLUEPRINT_NODES = 200;

    public const MAX_BLUEPRINT_RULES = 100;

    /** @var array<int, string> Safe settings keys allowed during Blueprint export/import (never includes encrypted secrets). */
    public const BLUEPRINT_SAFE_SETTINGS = [
        'antispam',
        'coin_welcome',
        'coin_referral',
        'wheel_enabled',
        'wheel_cost',
        'captcha_enabled',
        'captcha_style',
        'phone_lock_enabled',
        'phone_iran_only',
        'anti_link',
        'anti_username',
        'anti_forward',
        'word_filter_enabled',
        'max_warns',
        'warn_action',
        'warn_mute_hours',
        'group_welcome_enabled',
        'group_welcome_text',
        'leave_groups',
        'group_autodel_seconds',
        'min_withdraw',
        'allow_blueprint_share',
    ];

    /** @var array<string, array{title: string, badge: string, description: string, features: array<int, string>}> */
    public const TEMPLATES = [
        'creator_pro' => [
            'title' => 'ربات منوساز و فروشگاهی کامل',
            'badge' => 'پیشنهادی',
            'description' => 'ساختار چندسطحی منو و زیرمنو، کیف‌پول سکه، گردونهٔ شانس، دعوت زیرمجموعه و پشتیبانی دوطرفه.',
            'features' => ['زیرمنوهای تودرتو', 'سکه و گردونهٔ شانس', 'قفل کانال اختصاصی دکمه', 'پشتیبانی دوطرفه'],
        ],
        'uploader_vip' => [
            'title' => 'ربات آپلودر و اشتراک فایل VIP',
            'badge' => 'محبوب',
            'description' => 'ارسال فایل با رمز عبور، لینک کوتاه و مستقیم، عضویت اجباری و فروش فایل سکه‌ای.',
            'features' => ['تحویل آلبوم و رمز فایل', 'لینک دانلود و وب', 'فروش بسته با سکه', 'شمارندهٔ دانلود'],
        ],
        'support_desk' => [
            'title' => 'ربات پشتیبانی، تیکت و پاسخگوی خودکار',
            'badge' => 'تیکتینگ',
            'description' => 'پرسش‌های متداول با دستورها و کلیدواژهٔ خودکار به همراه ارسال تیکت مستقیم به مدیر.',
            'features' => ['پاسخگوی کلیدواژه', 'دستورهای /help و /faq', 'ارسال پیام به ادمین'],
        ],
        'airdrop' => [
            'title' => 'ربات ایردراپ، کیف‌پول و برداشت',
            'badge' => 'رمزارز',
            'description' => 'ثبت آدرس ولت، امتیاز زیرمجموعه، ثبت درخواست برداشت، جدول برترین‌ها و قوانین ایردراپ.',
            'features' => ['ثبت آدرس کیف‌پول', 'درخواست برداشت در پنل', 'جدول برترین‌ها', 'قفل شمارهٔ تماس'],
        ],
        'group_guard' => [
            'title' => 'ربات مدیریت گروه و ابزارهای هوشمند',
            'badge' => 'ضداسپم',
            'description' => 'ضدلینک، ضدیوزرنیم، فیلتر کلمات، اخطار و سکوت همراه با ابزار فونت، کد ملی و جستجوی کانال.',
            'features' => ['ضدلینک و ضدفوروارد', 'فیلتر کلمات و اخطار', 'ابزار کد ملی و فونت', 'جستجو در کانال'],
        ],
        'blank' => [
            'title' => 'ربات خام (شروع از صفر)',
            'badge' => 'سفارشی',
            'description' => 'یک ربات کاملاً خام برای طراحی منوها و دستورهای اختصاصی شما از صفر.',
            'features' => ['آزادی کامل در چیدمان', 'مناسب کد رونوشت'],
        ],
    ];

    public function __construct(
        private readonly TelegramClient $tg,
        private readonly CoinEconomyService $economy,
        private readonly ExternalFeedService $feeds,
        private readonly RustEngineClient $engine,
    ) {}

    /**
     * Validate a child bot token against format, master token collision, duplicate hash, and Telegram `getMe()`.
     *
     * @return array{ok: bool, username?: string, token_hash?: string, error?: string}
     */
    public function verifyBotToken(string $token, ?int $ignoreBotId = null): array
    {
        $token = trim($token);
        if (! preg_match('/^\d{5,}:[A-Za-z0-9_-]{20,}$/', $token)) {
            return ['ok' => false, 'error' => 'فرمت توکن BotFather نامعتبر است (مثال: 123456:ABCdef...).'];
        }

        $masterToken = trim((string) config('hajibot.bot.token', ''));
        if ($masterToken !== '' && hash_equals($masterToken, $token)) {
            return ['ok' => false, 'error' => 'امکان استفاده از توکن ربات اصلی پلتفرم به‌عنوان ربات فرزند وجود ندارد.'];
        }

        $tokenHash = hash('sha256', $token);
        $dup = ManagedBot::query()
            ->where('token_hash', $tokenHash)
            ->when($ignoreBotId !== null, fn ($q) => $q->where('id', '!=', $ignoreBotId))
            ->exists();

        if ($dup) {
            return ['ok' => false, 'error' => 'این توکن قبلاً برای ربات دیگری در پلتفرم ثبت شده است.'];
        }

        $me = $this->tg->withToken($token, fn (TelegramClient $client) => $client->getMe());
        if (! $me || empty($me['username'])) {
            return ['ok' => false, 'error' => 'توکن توسط سرور تلگرام تایید نشد. لطفاً صحت توکن BotFather را بررسی کنید.'];
        }

        return [
            'ok' => true,
            'username' => ltrim((string) $me['username'], '@'),
            'token_hash' => $tokenHash,
        ];
    }

    /**
     * @return array{ok: bool, bot?: ManagedBot, error?: string}
     */
    public function createBot(User $owner, array $data): array
    {
        $isSandbox = ! empty($data['is_sandbox']) || empty($data['bot_token']);
        $token = trim((string) ($data['bot_token'] ?? ''));
        $tokenHash = null;
        $username = trim((string) ($data['username'] ?? ''), '@ ');

        if (! $isSandbox && $token !== '') {
            $check = $this->verifyBotToken($token);
            if (! $check['ok']) {
                return ['ok' => false, 'error' => $check['error'] ?? 'توکن نامعتبر است.'];
            }
            $username = $check['username'] ?? $username;
            $tokenHash = $check['token_hash'] ?? null;
        } elseif (! $isSandbox) {
            return ['ok' => false, 'error' => 'برای ربات واقعی وارد کردن توکن BotFather الزامی است.'];
        }

        if ($username === '') {
            $username = 'bot_'.strtolower(Str::random(6));
        }

        $templateSlug = array_key_exists((string) ($data['template_slug'] ?? ''), self::TEMPLATES)
            ? (string) $data['template_slug']
            : 'creator_pro';

        $bot = DB::transaction(function () use ($owner, $data, $token, $tokenHash, $username, $isSandbox, $templateSlug): ?ManagedBot {
            /** @var User $lockedOwner */
            $lockedOwner = User::query()->lockForUpdate()->findOrFail($owner->id);
            $existingCount = $lockedOwner->bots()->count();
            $extraCost = ($existingCount >= max(1, (int) $lockedOwner->bot_slots) && ! $lockedOwner->isOwner())
                ? self::BOT_SLOT_EXTRA_COST
                : 0;

            if ($extraCost > 0) {
                if ($lockedOwner->coins < $extraCost) {
                    return null;
                }
                $lockedOwner->coins -= $extraCost;
                $lockedOwner->save();
                $owner->coins = $lockedOwner->coins;

                CoinTransaction::query()->create([
                    'user_id' => $lockedOwner->id,
                    'amount' => -$extraCost,
                    'balance_after' => $lockedOwner->coins,
                    'type' => 'create_bot',
                    'description' => 'هزینه ساخت ربات اضافه',
                    'meta' => ['existing_bots' => $existingCount],
                    'created_at' => now(),
                ]);
            }

            $bot = new ManagedBot([
                'uuid' => (string) Str::uuid(),
                'name' => trim((string) $data['name']),
                'username' => $username,
                'bot_token' => $token !== '' ? $token : null,
                'template_slug' => $templateSlug,
                'is_active' => true,
                'is_sandbox' => $isSandbox,
                'welcome_text' => ($data['welcome_text'] ?? '') !== '' ? (string) $data['welcome_text'] : "سلام {NAME} عزیز 👋\nبه <b>{BOTNAME}</b> خوش آمدید!\n\n🪙 موجودی سکهٔ فعلی شما: <code>{COIN}</code>",
                'fallback_text' => 'لطفاً از دکمه‌های منوی زیر استفاده کنید 👇',
                'blueprint_code' => 'HC-'.strtoupper(Str::random(8)),
                'settings' => [
                    'antispam' => true,
                    'coin_welcome' => 20,
                    'coin_referral' => 10,
                    'wheel_enabled' => true,
                    'wheel_cost' => 15,
                    'captcha_enabled' => false,
                    'captcha_style' => '1',
                    'phone_lock_enabled' => false,
                    'phone_iran_only' => false,
                    'anti_link' => $templateSlug === 'group_guard',
                    'anti_username' => $templateSlug === 'group_guard',
                    'anti_forward' => $templateSlug === 'group_guard',
                    'word_filter_enabled' => true,
                    'max_warns' => 3,
                    'warn_action' => 'mute',
                    'warn_mute_hours' => 24,
                    'group_welcome_enabled' => $templateSlug === 'group_guard',
                    'group_welcome_text' => '🌹 سلام {NAME} عزیز، به گروه خوش آمدید!',
                    'leave_groups' => false,
                    'group_autodel_seconds' => 0,
                    'min_withdraw' => 50,
                    'allow_blueprint_share' => false,
                ],
            ]);
            $bot->owner_id = $lockedOwner->id;
            $bot->token_hash = $tokenHash;
            $bot->webhook_secret = substr(hash('sha256', Str::random(32).microtime()), 0, 32);
            $bot->save();

            $this->seedTemplateNodes($bot, $bot->template_slug);

            return $bot;
        });

        if (! $bot) {
            return ['ok' => false, 'error' => 'سقف ربات‌های رایگان شما پر شده است و برای ربات اضافه حداقل '.self::BOT_SLOT_EXTRA_COST.' سکه نیاز دارید.'];
        }

        if (! $isSandbox && $token !== '') {
            $this->syncWebhook($bot);
        }

        return ['ok' => true, 'bot' => $bot];
    }

    public function syncWebhook(ManagedBot $bot): array
    {
        if (! $bot->bot_token || $bot->is_sandbox) {
            return ['ok' => false, 'description' => 'ربات در حالت شبیه‌ساز است یا توکن ندارد.'];
        }

        $url = route('bot.child.webhook', $bot->uuid);
        $res = $this->tg->withToken($bot->bot_token, fn (TelegramClient $client) => $client->call('setWebhook', [
            'url' => $url,
            'secret_token' => $bot->webhook_secret,
            'allowed_updates' => ['message', 'edited_message', 'callback_query', 'inline_query', 'chat_member', 'my_chat_member'],
        ]));

        return [
            'ok' => (bool) ($res && ! empty($res['ok'])),
            'description' => (string) ($res['description'] ?? 'عدم پاسخ تلگرام'),
        ];
    }

    public function deleteWebhookBestEffort(ManagedBot $bot): void
    {
        if (! $bot->bot_token || $bot->is_sandbox) {
            return;
        }
        try {
            $this->tg->withToken($bot->bot_token, fn (TelegramClient $client) => $client->call('deleteWebhook'));
        } catch (\Throwable) {
        }
    }

    public function syncCommands(ManagedBot $bot): array
    {
        if (! $bot->bot_token || $bot->is_sandbox) {
            return ['ok' => false, 'description' => 'فقط برای ربات‌های متصل به توکن واقعی فعال است.'];
        }

        $commandsMap = [
            'start' => 'شروع و منوی اصلی',
            'coins' => 'کیف پول سکه و معرفی',
            'help' => 'راهنمای استفاده از ربات',
        ];

        $custom = $bot->nodes()->active()->where('node_type', 'command')->get();
        foreach ($custom as $node) {
            $cmd = strtolower(ltrim((string) $node->trigger_value, '/'));
            if ($cmd !== '' && preg_match('/^[a-z0-9_]{1,32}$/', $cmd)) {
                $commandsMap[$cmd] = mb_substr($node->title, 0, 120) ?: 'دستور اختصاصی';
            }
        }

        $commands = [];
        foreach ($commandsMap as $command => $description) {
            $commands[] = ['command' => $command, 'description' => $description];
        }

        $res = $this->tg->withToken($bot->bot_token, fn (TelegramClient $client) => $client->setMyCommands($commands));

        return [
            'ok' => (bool) ($res && ! empty($res['ok'])),
            'description' => (string) ($res['description'] ?? 'عدم پاسخ تلگرام'),
        ];
    }

    /**
     * خروجی کد رونوشت (Blueprint JSON) — بدون هرگونه کلید رمزنگاری‌شده یا اطلاعات حساس.
     *
     * @return array<string, mixed>
     */
    public function exportBlueprint(ManagedBot $bot): array
    {
        $nodes = $bot->nodes()->orderBy('id')->get();
        $idMap = [];
        foreach ($nodes as $idx => $n) {
            $idMap[$n->id] = $idx + 1;
        }

        $serialized = [];
        foreach ($nodes as $n) {
            $serialized[] = [
                'ref_id' => $idMap[$n->id],
                'parent_ref' => $n->parent_id ? ($idMap[$n->parent_id] ?? null) : null,
                'title' => $n->title,
                'node_type' => $n->node_type,
                'display_mode' => $n->display_mode,
                'trigger_value' => $n->trigger_value,
                'response_text' => $n->response_text,
                'url' => $n->url,
                'payload_json' => $n->payload_json,
                'required_channel' => $n->required_channel,
                'coin_cost' => $n->coin_cost,
                'max_clicks' => $n->max_clicks,
                'expires_at' => $n->expires_at?->toIso8601String(),
                'lock_code' => $n->lock_code,
                'auto_edit' => $n->auto_edit,
                'row_order' => $n->row_order,
                'col_order' => $n->col_order,
                'is_active' => $n->is_active,
            ];
        }

        $kvGlobals = BotKvEntry::query()
            ->where('bot_id', $bot->id)
            ->where('scope', 'global')
            ->whereNull('bot_member_id')
            ->get()
            ->map(fn (BotKvEntry $kv) => ['key' => $kv->key, 'value' => $kv->value, 'numeric_value' => $kv->numeric_value])
            ->values()
            ->all();

        $textRules = BotTextRule::query()
            ->where('bot_id', $bot->id)
            ->get()
            ->map(fn (BotTextRule $r) => ['rule_type' => $r->rule_type, 'pattern' => $r->pattern, 'replacement' => $r->replacement, 'is_active' => $r->is_active])
            ->values()
            ->all();

        // Filter settings through explicit allowlist (strips `ai_api_key_enc` and any private keys!)
        $safeSettings = array_intersect_key(
            is_array($bot->settings) ? $bot->settings : [],
            array_flip(self::BLUEPRINT_SAFE_SETTINGS)
        );

        return [
            'version' => 3,
            'template_slug' => $bot->template_slug,
            'welcome_text' => $bot->welcome_text,
            'fallback_text' => $bot->fallback_text,
            'settings' => $safeSettings,
            'nodes' => $serialized,
            'kv_globals' => $kvGlobals,
            'text_rules' => $textRules,
        ];
    }

    public function importBlueprint(ManagedBot $targetBot, array $blueprint): int
    {
        if (empty($blueprint['nodes']) || ! is_array($blueprint['nodes'])) {
            return 0;
        }

        $count = DB::transaction(function () use ($targetBot, $blueprint): int {
            if (! empty($blueprint['welcome_text'])) {
                $targetBot->welcome_text = mb_substr((string) $blueprint['welcome_text'], 0, 3500);
            }
            if (isset($blueprint['fallback_text'])) {
                $targetBot->fallback_text = mb_substr((string) $blueprint['fallback_text'], 0, 1500);
            }
            if (is_array($blueprint['settings'] ?? null)) {
                $sanitized = $this->sanitizeBlueprintSettings($blueprint['settings']);
                $targetBot->settings = array_merge($targetBot->settings ?? [], $sanitized);
            }
            $targetBot->save();

            // Bulk delete bypasses model events -> explicit cache flush after transaction
            $targetBot->nodes()->delete();
            $refToNewId = [];
            $pendingParents = [];
            $count = 0;

            $allowedTypes = [
                'submenu', 'message', 'bundle', 'url', 'command', 'keyword', 'coins', 'wheel',
                'support', 'rss', 'api', 'leaderboard', 'chart', 'channel_search', 'utility',
                'wallet', 'withdraw', 'db_inc', 'ai_chat',
            ];

            foreach (array_slice($blueprint['nodes'], 0, self::MAX_BLUEPRINT_NODES) as $row) {
                if (! is_array($row) || empty($row['title'])) {
                    continue;
                }
                $type = in_array($row['node_type'] ?? 'message', $allowedTypes, true)
                    ? (string) $row['node_type']
                    : 'message';

                $url = null;
                if (isset($row['url']) && is_string($row['url'])) {
                    $rawUrl = trim($row['url']);
                    if (in_array($type, ['rss', 'api'], true)) {
                        // SSRF check on server-fetched URLs
                        $url = $this->feeds->isSafePublicUrl($rawUrl) ? mb_substr($rawUrl, 0, 500) : null;
                    } elseif (preg_match('#^(https?://|tg://)#i', $rawUrl)) {
                        $url = mb_substr($rawUrl, 0, 500);
                    }
                }

                $expiresAt = null;
                if (! empty($row['expires_at']) && is_string($row['expires_at'])) {
                    try {
                        $expiresAt = Carbon::parse($row['expires_at']);
                    } catch (\Throwable) {
                        $expiresAt = null;
                    }
                }

                $payloadJson = is_array($row['payload_json'] ?? null)
                    ? $this->sanitizeBlueprintPayload($row['payload_json'], $type)
                    : null;

                $created = BotNode::query()->create([
                    'bot_id' => $targetBot->id,
                    'parent_id' => null,
                    'title' => mb_substr((string) $row['title'], 0, 120),
                    'node_type' => $type,
                    'display_mode' => ($row['display_mode'] ?? 'reply') === 'inline' ? 'inline' : 'reply',
                    'trigger_value' => isset($row['trigger_value']) && is_scalar($row['trigger_value']) ? mb_substr((string) $row['trigger_value'], 0, 120) : null,
                    'response_text' => isset($row['response_text']) && is_scalar($row['response_text']) ? mb_substr((string) $row['response_text'], 0, 4000) : null,
                    'url' => $url,
                    'payload_json' => $payloadJson,
                    'required_channel' => isset($row['required_channel']) && is_scalar($row['required_channel']) ? mb_substr((string) $row['required_channel'], 0, 120) : null,
                    'coin_cost' => min(100000, max(0, (int) ($row['coin_cost'] ?? 0))),
                    'max_clicks' => ! empty($row['max_clicks']) ? min(1000000, max(1, (int) $row['max_clicks'])) : null,
                    'expires_at' => $expiresAt,
                    'lock_code' => isset($row['lock_code']) && is_scalar($row['lock_code']) ? mb_substr((string) $row['lock_code'], 0, 64) : null,
                    'auto_edit' => (bool) ($row['auto_edit'] ?? false),
                    'row_order' => min(999, max(0, (int) ($row['row_order'] ?? 0))),
                    'col_order' => min(999, max(0, (int) ($row['col_order'] ?? 0))),
                    'is_active' => (bool) ($row['is_active'] ?? true),
                ]);

                if (isset($row['ref_id'])) {
                    $refToNewId[$row['ref_id']] = $created->id;
                }
                if (! empty($row['parent_ref'])) {
                    $pendingParents[] = [$created, $row['parent_ref']];
                }
                $count++;
            }

            // Two-pass parent linking handles out-of-order parent_ref cleanly
            foreach ($pendingParents as [$node, $parentRef]) {
                $pid = $refToNewId[$parentRef] ?? null;
                if ($pid !== null && $pid !== $node->id) {
                    $node->parent_id = $pid;
                    $node->save();
                }
            }

            if (is_array($blueprint['kv_globals'] ?? null)) {
                foreach (array_slice($blueprint['kv_globals'], 0, self::MAX_BLUEPRINT_RULES) as $kv) {
                    if (! empty($kv['key']) && preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $kv['key'])) {
                        BotKvEntry::query()->updateOrCreate(
                            [
                                'bot_id' => $targetBot->id,
                                'scope' => 'global',
                                'key' => strtoupper((string) $kv['key']),
                                'member_scope_key' => 0,
                            ],
                            [
                                'bot_member_id' => null,
                                'value' => mb_substr((string) ($kv['value'] ?? ''), 0, 2000),
                                'numeric_value' => (int) ($kv['numeric_value'] ?? 0),
                            ]
                        );
                    }
                }
            }

            if (is_array($blueprint['text_rules'] ?? null)) {
                $targetBot->textRules()->delete();
                foreach (array_slice($blueprint['text_rules'], 0, self::MAX_BLUEPRINT_RULES) as $rule) {
                    if (! empty($rule['pattern']) && in_array($rule['rule_type'] ?? 'replace', ['replace', 'filter'], true)) {
                        BotTextRule::query()->create([
                            'bot_id' => $targetBot->id,
                            'rule_type' => $rule['rule_type'],
                            'pattern' => mb_substr((string) $rule['pattern'], 0, 200),
                            'replacement' => isset($rule['replacement']) ? mb_substr((string) $rule['replacement'], 0, 500) : null,
                            'is_active' => (bool) ($rule['is_active'] ?? true),
                        ]);
                    }
                }
            }

            return $count;
        });

        Cache::forget('hb.bot.nodes.'.$targetBot->id);
        Cache::forget("hb.bot.rules.{$targetBot->id}.replace");
        Cache::forget("hb.bot.rules.{$targetBot->id}.filter");
        $this->engine->invalidateAfterCommit(null, (int) $targetBot->id);

        return $count;
    }

    /**
     * Strictly type-check and bound imported blueprint settings to prevent coin-farming,
     * DoS values, or nested array injection.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function sanitizeBlueprintSettings(array $raw): array
    {
        $out = [];
        $boolKeys = [
            'antispam', 'wheel_enabled', 'captcha_enabled', 'phone_lock_enabled', 'phone_iran_only',
            'anti_link', 'anti_username', 'anti_forward', 'word_filter_enabled',
            'group_welcome_enabled', 'leave_groups', 'allow_blueprint_share',
        ];
        $intBounds = [
            'coin_welcome' => [0, 10000],
            'coin_referral' => [0, 10000],
            'wheel_cost' => [15, 100000],
            'max_warns' => [1, 20],
            'warn_mute_hours' => [1, 720],
            'group_autodel_seconds' => [0, 86400],
            'min_withdraw' => [1, 1000000],
        ];

        foreach ($boolKeys as $key) {
            if (array_key_exists($key, $raw) && is_scalar($raw[$key])) {
                $out[$key] = filter_var($raw[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }
        foreach ($intBounds as $key => [$min, $max]) {
            if (array_key_exists($key, $raw) && is_numeric($raw[$key])) {
                $out[$key] = min($max, max($min, (int) $raw[$key]));
            }
        }
        if (array_key_exists('captcha_style', $raw) && is_scalar($raw['captcha_style'])) {
            $style = (string) $raw['captcha_style'];
            $out['captcha_style'] = in_array($style, ['2', 'math'], true) ? '2' : '1';
        }
        if (array_key_exists('warn_action', $raw) && is_scalar($raw['warn_action'])) {
            $out['warn_action'] = $raw['warn_action'] === 'ban' ? 'ban' : 'mute';
        }
        if (array_key_exists('group_welcome_text', $raw) && is_scalar($raw['group_welcome_text'])) {
            $out['group_welcome_text'] = mb_substr(trim((string) $raw['group_welcome_text']), 0, 1000);
        }

        return $out;
    }

    /**
     * Sanitize imported node `payload_json` (allowlisted keys, bounded scalars, SSRF-checked `url`).
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function sanitizeBlueprintPayload(array $raw, string $nodeType): ?array
    {
        $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE);
        if ($encoded === false || strlen($encoded) > 8192) {
            return null;
        }

        $clean = [];
        if (isset($raw['scope']) && is_string($raw['scope']) && in_array($raw['scope'], ['global', 'member', 'score'], true)) {
            $clean['scope'] = $raw['scope'];
        }
        if (isset($raw['metric']) && is_string($raw['metric']) && in_array($raw['metric'], ['coins', 'score'], true)) {
            $clean['metric'] = $raw['metric'];
        }
        if (isset($raw['delta']) && is_numeric($raw['delta'])) {
            $clean['delta'] = min(10000, max(-10000, (int) $raw['delta']));
        }
        if (isset($raw['action']) && is_string($raw['action']) && in_array($raw['action'], ['menu', 'eid'], true)) {
            $clean['action'] = $raw['action'];
        }
        if (isset($raw['channel']) && is_string($raw['channel'])) {
            $ch = ltrim(trim($raw['channel']), '@ ');
            if (preg_match('/^[A-Za-z0-9_]{3,64}$/', $ch)) {
                $clean['channel'] = $ch;
            }
        }
        if (isset($raw['key']) && is_string($raw['key'])) {
            $k = strtoupper(trim($raw['key']));
            if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $k)) {
                $clean['key'] = $k;
            }
        }
        if (isset($raw['url']) && is_string($raw['url'])) {
            $rawUrl = trim($raw['url']);
            if (in_array($nodeType, ['rss', 'api'], true)) {
                if ($this->feeds->isSafePublicUrl($rawUrl)) {
                    $clean['url'] = mb_substr($rawUrl, 0, 500);
                }
            } elseif (preg_match('#^(https?://|tg://)#i', $rawUrl)) {
                $clean['url'] = mb_substr($rawUrl, 0, 500);
            }
        }
        if ($nodeType === 'ai_chat') {
            if (isset($raw['ai_model']) && is_string($raw['ai_model']) && array_key_exists($raw['ai_model'], AiResponderService::MODELS)) {
                $clean['ai_model'] = $raw['ai_model'];
            }
            if (isset($raw['ai_system_prompt']) && is_string($raw['ai_system_prompt'])) {
                $clean['ai_system_prompt'] = mb_substr(trim($raw['ai_system_prompt']), 0, 4000);
            }
            if (isset($raw['ai_max_tokens']) && is_numeric($raw['ai_max_tokens'])) {
                $clean['ai_max_tokens'] = min(4096, max(128, (int) $raw['ai_max_tokens']));
            }
            if (isset($raw['ai_turn_cost']) && is_numeric($raw['ai_turn_cost'])) {
                $clean['ai_turn_cost'] = min(10000, max(0, (int) $raw['ai_turn_cost']));
            }
            if (! empty($raw['ai_single_turn']) && is_scalar($raw['ai_single_turn'])) {
                $clean['ai_single_turn'] = (bool) $raw['ai_single_turn'];
            }
        }

        return $clean !== [] ? $clean : null;
    }

    public function transferOwnership(ManagedBot $bot, User $newOwner): void
    {
        $oldBotSnapshot = clone $bot;

        DB::transaction(function () use ($bot, $newOwner): void {
            $settings = is_array($bot->settings) ? $bot->settings : [];
            unset($settings['ai_api_key_enc']);

            $bot->owner_id = $newOwner->id;
            $bot->bot_token = null;
            $bot->token_hash = null;
            $bot->is_sandbox = true;
            $bot->webhook_secret = substr(hash('sha256', Str::random(32).microtime()), 0, 32);
            $bot->settings = $settings;
            $bot->save();

            // Revoke former owner privileges inside `bot_members` so previous owner loses admin/owner bypasses
            BotMember::query()
                ->where('bot_id', $bot->id)
                ->where('role', 'owner')
                ->update(['role' => 'member']);

            BotListing::query()
                ->where('bot_id', $bot->id)
                ->where('status', 'active')
                ->update(['status' => 'paused']);
        });

        $this->deleteWebhookBestEffort($oldBotSnapshot);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function purchaseListing(BotListing $listing, User $buyer): array
    {
        $oldBotForWebhookCleanup = null;

        $result = DB::transaction(function () use ($listing, $buyer, &$oldBotForWebhookCleanup): array {
            /** @var BotListing $locked */
            $locked = BotListing::query()->lockForUpdate()->findOrFail($listing->id);
            if ($locked->status !== 'active') {
                return ['ok' => false, 'message' => 'این آگهی دیگر فعال نیست.'];
            }
            if ($locked->seller_id === $buyer->id) {
                return ['ok' => false, 'message' => 'امکان خرید آگهی خودتان وجود ندارد.'];
            }
            if (in_array($locked->deal_type, ['negotiable', 'barter'], true)) {
                return ['ok' => false, 'message' => 'این آگهی به صورت «'.$locked->dealLabel().'» ثبت شده است؛ لطفاً مستقیماً با فروشنده هماهنگ کنید.'];
            }
            // Reject non-'bot' listings before debiting coins until automated bundle/template transfer is implemented
            if ($locked->listing_type !== 'bot') {
                return ['ok' => false, 'message' => 'خرید خودکار در حال حاضر فقط برای آگهی‌های نوع «ربات» پشتیبانی می‌شود.'];
            }

            if (! $locked->bot_id) {
                return ['ok' => false, 'message' => 'ربات مرتبط با این آگهی دیگر موجود نیست.'];
            }
            $bot = ManagedBot::query()->lockForUpdate()->find($locked->bot_id);
            if (! $bot || (int) $bot->owner_id !== (int) $locked->seller_id) {
                return ['ok' => false, 'message' => 'ربات مرتبط با این آگهی حذف شده یا مالک آن تغییر کرده است.'];
            }

            $price = $locked->deal_type === 'free' ? 0 : max(0, (int) $locked->price_coins);
            if ($price > 0) {
                // Canonical ascending user lock order prevents AB-BA deadlocks with concurrent transfers
                $ids = [(int) $buyer->id, (int) $locked->seller_id];
                sort($ids);
                $first = User::query()->lockForUpdate()->findOrFail($ids[0]);
                $second = User::query()->lockForUpdate()->findOrFail($ids[1]);
                $lockedBuyer = $first->id === $buyer->id ? $first : $second;
                $lockedSeller = $first->id === $locked->seller_id ? $first : $second;

                if ($lockedBuyer->coins < $price) {
                    return ['ok' => false, 'message' => "موجودی سکه کافی نیست (نیازمند {$price} سکه)."];
                }

                $now = now();
                $lockedBuyer->coins -= $price;
                $lockedBuyer->save();
                $buyer->coins = $lockedBuyer->coins;

                $lockedSeller->coins += $price;
                $lockedSeller->save();

                CoinTransaction::query()->create([
                    'user_id' => $lockedBuyer->id,
                    'amount' => -$price,
                    'balance_after' => $lockedBuyer->coins,
                    'type' => 'buy_listing',
                    'description' => "خرید «{$locked->title}»",
                    'meta' => ['listing_id' => $locked->id],
                    'created_at' => $now,
                ]);
                CoinTransaction::query()->create([
                    'user_id' => $lockedSeller->id,
                    'amount' => $price,
                    'balance_after' => $lockedSeller->coins,
                    'type' => 'sell_listing',
                    'description' => "فروش «{$locked->title}»",
                    'meta' => ['listing_id' => $locked->id, 'buyer_id' => $lockedBuyer->id],
                    'created_at' => $now,
                ]);
            }

            $oldBotForWebhookCleanup = clone $bot;
            $settings = is_array($bot->settings) ? $bot->settings : [];
            unset($settings['ai_api_key_enc']);

            // Strip seller's private token & AI key and rotate webhook_secret on ownership transfer
            $bot->owner_id = $buyer->id;
            $bot->bot_token = null;
            $bot->token_hash = null;
            $bot->is_sandbox = true;
            $bot->webhook_secret = substr(hash('sha256', Str::random(32).microtime()), 0, 32);
            $bot->settings = $settings;
            $bot->save();

            // Demote former owner inside `bot_members` and pause any other active listings for this bot
            BotMember::query()
                ->where('bot_id', $bot->id)
                ->where('role', 'owner')
                ->update(['role' => 'member']);

            BotListing::query()
                ->where('bot_id', $bot->id)
                ->where('id', '!=', $locked->id)
                ->where('status', 'active')
                ->update(['status' => 'paused']);

            $locked->status = 'sold';
            $locked->buyer_id = $buyer->id;
            $locked->sold_at = now();
            $locked->save();

            return ['ok' => true, 'message' => "خرید «{$locked->title}» با موفقیت انجام شد! توکن و کلیدهای خصوصی فروشنده پاک‌سازی شدند؛ اکنون می‌توانید توکن اختصاصی خود را در استودیو متصل کنید."];
        });

        if ($oldBotForWebhookCleanup instanceof ManagedBot) {
            $this->deleteWebhookBestEffort($oldBotForWebhookCleanup);
        }

        return $result;
    }

    public function seedTemplateNodes(ManagedBot $bot, string $template): void
    {
        if ($template === 'blank') {
            return;
        }

        if ($template === 'airdrop') {
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '💼 ثبت آدرس کیف پول',
                'node_type' => 'wallet',
                'display_mode' => 'reply',
                'response_text' => 'لطفاً آدرس کیف پول (TRX / TRC20 / TON) خود را ارسال کنید:',
                'row_order' => 0,
                'col_order' => 0,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '💸 برداشت پاداش',
                'node_type' => 'withdraw',
                'display_mode' => 'reply',
                'row_order' => 0,
                'col_order' => 1,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '💰 زیرمجموعه و موجودی',
                'node_type' => 'coins',
                'display_mode' => 'reply',
                'row_order' => 1,
                'col_order' => 0,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '🏆 برترین‌های ایردراپ',
                'node_type' => 'leaderboard',
                'display_mode' => 'reply',
                'row_order' => 1,
                'col_order' => 1,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '📜 قوانین ایردراپ',
                'node_type' => 'message',
                'display_mode' => 'reply',
                'response_text' => "📌 <b>قوانین شرکت در ایردراپ {BOTNAME}</b>\n\n۱) خروج از کانال‌های اسپانسر باعث لغو پاداش می‌شود.\n۲) هر کاربر تنها با یک حساب کاربری مجاز به ثبت برداشت است.",
                'row_order' => 2,
            ]);

            return;
        }

        if ($template === 'group_guard') {
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '🧰 ابزارهای هوشمند',
                'node_type' => 'utility',
                'display_mode' => 'reply',
                'response_text' => "🛠 <b>ابزارهای کاربردی {BOTNAME}</b>\nبرای بررسی کد ملی بنویسید: <code>meli 0012345678</code>\nبرای فونت زیبا بنویسید: <code>font HajiBot</code>",
                'row_order' => 0,
                'col_order' => 0,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '📊 نمودار آمار ربات',
                'node_type' => 'chart',
                'display_mode' => 'reply',
                'row_order' => 0,
                'col_order' => 1,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '🏆 جدول برترین‌ها',
                'node_type' => 'leaderboard',
                'display_mode' => 'reply',
                'row_order' => 1,
                'col_order' => 0,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '💬 پشتیبانی و تیکت',
                'node_type' => 'support',
                'display_mode' => 'reply',
                'row_order' => 1,
                'col_order' => 1,
            ]);

            return;
        }

        if ($template === 'support_desk') {
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '📖 سوالات متداول',
                'node_type' => 'message',
                'display_mode' => 'reply',
                'response_text' => "📌 <b>پرسش‌های پرتکرار</b>\n\n۱) سفارش‌ها به‌صورت آنی پردازش می‌شوند.\n۲) برای ارتباط مستقیم، دکمهٔ «💬 ارسال پیام به پشتیبانی» را بزنید.",
                'row_order' => 0,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '💬 ارسال پیام به پشتیبانی',
                'node_type' => 'support',
                'display_mode' => 'reply',
                'response_text' => 'پیام خود را بنویسید تا مستقیم برای مدیر ارسال شود:',
                'row_order' => 1,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => 'راهنمای سریع',
                'node_type' => 'command',
                'trigger_value' => 'help',
                'response_text' => "سلام {NAME} عزیز!\nاز دستور <code>/start</code> برای بازگشت به منوی اصلی استفاده کنید.",
            ]);

            return;
        }

        if ($template === 'uploader_vip') {
            $vipMenu = BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '📦 آرشیو فایل‌های VIP',
                'node_type' => 'submenu',
                'display_mode' => 'reply',
                'response_text' => '👇 یکی از بخش‌های زیر را انتخاب کنید:',
                'row_order' => 0,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'parent_id' => $vipMenu->id,
                'title' => '💎 دریافت پکیج ویژه (۲۰ سکه)',
                'node_type' => 'message',
                'display_mode' => 'reply',
                'coin_cost' => 20,
                'response_text' => '✅ دسترسی VIP برای شما فعال شد! اکنون می‌توانید از بخش وب یا لینک اختصاصی فایل را دریافت کنید.',
                'row_order' => 0,
            ]);
            BotNode::query()->create([
                'bot_id' => $bot->id,
                'title' => '💰 کیف پول و زیرمجموعه',
                'node_type' => 'coins',
                'display_mode' => 'reply',
                'row_order' => 1,
            ]);

            return;
        }

        // قالب کامل creator_pro (مشابه Haji2.php)
        $servicesMenu = BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => '🛠 خدمات و بخش‌های ما',
            'node_type' => 'submenu',
            'display_mode' => 'reply',
            'response_text' => '👇 یکی از زیربخش‌ها را انتخاب کنید:',
            'row_order' => 0,
            'col_order' => 0,
        ]);
        BotNode::query()->create([
            'bot_id' => $bot->id,
            'parent_id' => $servicesMenu->id,
            'title' => '📢 اطلاعیه ویژه',
            'node_type' => 'message',
            'display_mode' => 'inline',
            'auto_edit' => true,
            'response_text' => "سلام {NAME} عزیز!\nاین پیام با دکمهٔ شیشه‌ای و قابلیت ویرایش خودکار نمایش داده می‌شود.\n🕒 ساعت: {TIME}",
            'row_order' => 0,
        ]);
        BotNode::query()->create([
            'bot_id' => $bot->id,
            'parent_id' => $servicesMenu->id,
            'title' => '🎁 جایزه عضویت کانال',
            'node_type' => 'message',
            'display_mode' => 'reply',
            'response_text' => '✅ ممنون از همراهی شما!',
            'row_order' => 1,
        ]);
        BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => '🔄 گردونه شانس',
            'node_type' => 'wheel',
            'display_mode' => 'reply',
            'row_order' => 1,
            'col_order' => 0,
        ]);
        BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => '💰 سکه و زیرمجموعه',
            'node_type' => 'coins',
            'display_mode' => 'reply',
            'row_order' => 1,
            'col_order' => 1,
        ]);
        BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => '💬 ارتباط با پشتیبانی',
            'node_type' => 'support',
            'display_mode' => 'reply',
            'row_order' => 2,
            'col_order' => 0,
        ]);
    }
}
