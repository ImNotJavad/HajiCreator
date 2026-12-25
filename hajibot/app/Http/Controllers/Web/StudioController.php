<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AirdropClaim;
use App\Models\BotBroadcast;
use App\Models\BotKvEntry;
use App\Models\BotListing;
use App\Models\BotMember;
use App\Models\BotNode;
use App\Models\BotSupportMessage;
use App\Models\BotTextRule;
use App\Models\LockChannel;
use App\Models\ManagedBot;
use App\Models\MediaBundle;
use App\Models\User;
use App\Services\AiResponderService;
use App\Services\ExternalFeedService;
use App\Services\MediaManagementService;
use App\Services\MultiBotService;
use App\Services\RustEngineClient;
use App\Services\TelegramClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StudioController extends Controller
{
    public const STUDIO_SIM_TG_ID = 888000111;

    public function index(Request $request): View
    {
        $user = $request->user();
        $bots = $user->bots()->withCount(['nodes', 'members', 'bundles'])->get();

        return view('web.studio.index', [
            'user' => $user,
            'bots' => $bots,
            'templates' => MultiBotService::TEMPLATES,
            'extraCost' => MultiBotService::BOT_SLOT_EXTRA_COST,
        ]);
    }

    public function store(Request $request, MultiBotService $multiBot): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'bot_token' => ['nullable', 'string', 'max:120'],
            'username' => ['nullable', 'string', 'max:100'],
            'template_slug' => ['required', 'in:'.implode(',', array_keys(MultiBotService::TEMPLATES))],
            'is_sandbox' => ['nullable', 'boolean'],
            'welcome_text' => ['nullable', 'string', 'max:4000'],
        ]);

        $res = $multiBot->createBot($request->user(), [
            'name' => $data['name'],
            'bot_token' => $data['bot_token'] ?? '',
            'username' => $data['username'] ?? '',
            'template_slug' => $data['template_slug'],
            'is_sandbox' => $request->boolean('is_sandbox') || empty($data['bot_token']),
            'welcome_text' => $data['welcome_text'] ?? null,
        ]);

        if (! $res['ok']) {
            return back()->withErrors(['bot_token' => $res['error'] ?? 'خطا در ساخت ربات'])->withInput();
        }

        /** @var ManagedBot $bot */
        $bot = $res['bot'];

        return redirect()->route('studio.bots.show', $bot)->with('status', "ربات «{$bot->name}» با موفقیت ساخته شد! اکنون منوها را طراحی و در شبیه‌ساز تست کنید.");
    }

    public function show(Request $request, ManagedBot $bot, MultiBotService $multiBot, AiResponderService $ai): View
    {
        $this->authorizeBot($request, $bot);

        $nodes = $bot->nodes()->with('bundle')->orderBy('row_order')->orderBy('col_order')->orderBy('id')->get();
        $submenus = $nodes->where('node_type', 'submenu')->values();
        // Strictly show bundles owned by this child bot (aligned 1:1 with Rust `bundle.bot_id == Some(bot.id)`)
        $bundles = MediaBundle::query()
            ->where('bot_id', $bot->id)
            ->orderByDesc('id')
            ->get();
        $locks = $bot->locks()->orderBy('id')->get();
        $kvEntries = $bot->kvEntries()->with('member')->orderBy('scope')->orderBy('key')->limit(50)->get();
        $textRules = $bot->textRules()->orderBy('rule_type')->orderByDesc('id')->get();
        $claims = $bot->airdropClaims()->with('member')->limit(30)->get();
        $topMembers = $bot->members()->orderByDesc('coins')->limit(10)->get();
        $memberSearch = trim((string) $request->query('member_q', ''));
        $members = $bot->members()
            ->when($memberSearch !== '', function ($q) use ($memberSearch): void {
                $like = '%'.strtr($memberSearch, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $op = $q->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
                $q->where(function ($sub) use ($memberSearch, $like, $op): void {
                    $sub->whereRaw("name {$op} ? ESCAPE '!'", [$like])
                        ->orWhereRaw("username {$op} ? ESCAPE '!'", [$like]);
                    if (ctype_digit($memberSearch)) {
                        $sub->orWhere('user_telegram_id', (int) $memberSearch);
                    }
                });
            })
            ->orderByDesc('id')
            ->limit(40)
            ->get();
        $supportMessages = $bot->supportMessages()->with('member')->limit(40)->get();
        $unreadSupportCount = $bot->supportMessages()->where('sender_role', 'member')->where('is_read', false)->count();
        $broadcasts = $bot->broadcasts()->limit(15)->get();
        $blueprintJson = json_encode($multiBot->exportBlueprint($bot), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return view('web.studio.show', [
            'bot' => $bot,
            'nodes' => $nodes,
            'submenus' => $submenus,
            'bundles' => $bundles,
            'locks' => $locks,
            'kvEntries' => $kvEntries,
            'textRules' => $textRules,
            'claims' => $claims,
            'topMembers' => $topMembers,
            'members' => $members,
            'memberSearch' => $memberSearch,
            'supportMessages' => $supportMessages,
            'unreadSupportCount' => $unreadSupportCount,
            'broadcasts' => $broadcasts,
            'aiModels' => AiResponderService::MODELS,
            'hasCustomAiKey' => $ai->hasCustomKey($bot),
            'hasGlobalAiKey' => trim((string) config('hajibot.ai.gemini_api_key', '')) !== '',
            'blueprintJson' => $blueprintJson,
            'webhookUrl' => route('bot.child.webhook', $bot->uuid),
        ]);
    }

    public function updateBot(Request $request, ManagedBot $bot, MultiBotService $multiBot, AiResponderService $ai): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'welcome_text' => ['nullable', 'string', 'max:4000'],
            'fallback_text' => ['nullable', 'string', 'max:1000'],
            'bot_token' => ['nullable', 'string', 'max:120'],
            'ai_api_key' => ['nullable', 'string', 'max:250'],
            'clear_ai_api_key' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'allow_blueprint_share' => ['nullable', 'boolean'],
            'transfer_to' => ['nullable', 'string', 'max:255'],
        ]);

        $bot->name = $data['name'];
        $bot->welcome_text = $data['welcome_text'] ?? null;
        $bot->fallback_text = $data['fallback_text'] ?? null;
        $bot->is_active = $request->boolean('is_active');

        $settings = $bot->settings ?? [];
        if ($request->has('allow_blueprint_share')) {
            $settings['allow_blueprint_share'] = $request->boolean('allow_blueprint_share');
        }
        if ($request->boolean('clear_ai_api_key')) {
            unset($settings['ai_api_key_enc']);
        } elseif (! empty($data['ai_api_key'])) {
            $settings['ai_api_key_enc'] = $ai->encryptKey($data['ai_api_key']);
        }
        $bot->settings = $settings;

        if (! empty($data['bot_token'])) {
            $check = $multiBot->verifyBotToken($data['bot_token'], $bot->id);
            if (! $check['ok']) {
                return back()->withErrors(['bot_token' => $check['error'] ?? 'توکن جدید نامعتبر است.']);
            }
            $bot->bot_token = trim($data['bot_token']);
            $bot->token_hash = $check['token_hash'] ?? null;
            if (! empty($check['username'])) {
                $bot->username = $check['username'];
            }
            $bot->is_sandbox = false;
        }

        $bot->save();

        if (! empty($data['bot_token'])) {
            $multiBot->syncWebhook($bot);
        }

        if (! empty($data['transfer_to'])) {
            $target = trim($data['transfer_to']);
            $newOwner = ctype_digit($target)
                ? User::query()->where('telegram_id', (int) $target)->orWhere('id', (int) $target)->first()
                : User::query()->where('email', $target)->first();
            if (! $newOwner) {
                return back()->withErrors(['transfer_to' => 'کاربر مقصد برای انتقال مالکیت پیدا نشد.']);
            }
            $multiBot->transferOwnership($bot, $newOwner);

            return redirect()->route('studio.index')->with('status', "مالکیت ربات {$bot->name} به {$newOwner->name} منتقل شد.");
        }

        return back()->with('status', 'تنظیمات ربات ذخیره شد.');
    }

    public function destroyBot(Request $request, ManagedBot $bot, MultiBotService $multiBot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        $multiBot->deleteWebhookBestEffort($bot);
        $bot->delete();

        return redirect()->route('studio.index')->with('status', 'ربات حذف شد.');
    }

    public function storeNode(Request $request, ManagedBot $bot, ExternalFeedService $feeds): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        $attrs = $this->validateNodeAttributes($request, $bot, $feeds);

        BotNode::query()->create(array_merge($attrs, [
            'bot_id' => $bot->id,
            'is_active' => true,
        ]));

        return back()->with('status', "گره «{$attrs['title']}» به ساختار ربات اضافه شد.");
    }

    public function updateNode(Request $request, ManagedBot $bot, BotNode $node, ExternalFeedService $feeds): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($node->bot_id === $bot->id, 403);

        $attrs = $this->validateNodeAttributes($request, $bot, $feeds, $node);
        if ($request->has('is_active_edit') || $request->has('is_active')) {
            $attrs['is_active'] = $request->boolean('is_active');
        }

        $node->update($attrs);

        return back()->with('status', "گره «{$node->title}» با موفقیت ویرایش شد.");
    }

    public function toggleNode(Request $request, ManagedBot $bot, BotNode $node): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($node->bot_id === $bot->id, 403);

        $node->is_active = ! $node->is_active;
        $node->save();

        return back()->with('status', $node->is_active ? "گره «{$node->title}» فعال شد." : "گره «{$node->title}» متوقف شد.");
    }

    public function duplicateNode(Request $request, ManagedBot $bot, BotNode $node): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($node->bot_id === $bot->id, 403);

        $copy = $node->replicate(['clicks_count']);
        $copy->title = mb_substr($node->title.' (کپی)', 0, 120);
        if ($copy->node_type === 'command' && $copy->trigger_value) {
            $copy->trigger_value = mb_substr($copy->trigger_value.'_copy', 0, 32);
        }
        $copy->clicks_count = 0;
        $copy->save();

        return back()->with('status', "یک نسخه کپی از «{$node->title}» ایجاد شد.");
    }

    public function destroyNode(Request $request, ManagedBot $bot, BotNode $node): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($node->bot_id === $bot->id, 403);
        $node->delete();

        return back()->with('status', 'دکمه / گره حذف شد.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateNodeAttributes(
        Request $request,
        ManagedBot $bot,
        ExternalFeedService $feeds,
        ?BotNode $editingNode = null
    ): array {
        $data = $request->validate([
            'parent_id' => ['nullable', 'integer'],
            'title' => ['required', 'string', 'max:120'],
            'node_type' => ['required', 'in:submenu,message,bundle,url,command,keyword,coins,wheel,support,rss,api,leaderboard,chart,channel_search,utility,wallet,withdraw,db_inc,ai_chat'],
            'display_mode' => ['required', 'in:reply,inline'],
            'trigger_value' => ['nullable', 'string', 'max:120'],
            'response_text' => ['nullable', 'string', 'max:4000'],
            'bundle_id' => ['nullable', 'integer', 'exists:media_bundles,id'],
            'url' => ['nullable', 'string', 'max:500'],
            'required_channel' => ['nullable', 'string', 'max:120'],
            'coin_cost' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'max_clicks' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'expires_at' => ['nullable', 'date'],
            'lock_code' => ['nullable', 'string', 'max:64'],
            'payload_scope' => ['nullable', 'in:global,member,score'],
            'payload_metric' => ['nullable', 'in:coins,score'],
            'payload_delta' => ['nullable', 'integer', 'min:-10000', 'max:10000'],
            'payload_utility' => ['nullable', 'in:menu,eid'],
            'ai_model' => ['nullable', 'in:'.implode(',', array_keys(AiResponderService::MODELS))],
            'ai_system_prompt' => ['nullable', 'string', 'max:4000'],
            'ai_max_tokens' => ['nullable', 'integer', 'min:128', 'max:4096'],
            'ai_turn_cost' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'ai_single_turn' => ['nullable', 'boolean'],
            'auto_edit' => ['nullable', 'boolean'],
            'row_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'col_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $parentId = ! empty($data['parent_id']) ? (int) $data['parent_id'] : null;
        if ($parentId !== null) {
            abort_unless(BotNode::query()->where('bot_id', $bot->id)->where('id', $parentId)->exists(), 403);
            if ($editingNode !== null && ($parentId === $editingNode->id || $this->isDescendantNode($bot->id, $editingNode->id, $parentId))) {
                throw ValidationException::withMessages([
                    'parent_id' => 'امکان انتخاب خود گره یا زیرمجموعه‌هایش به‌عنوان والد وجود ندارد.',
                ]);
            }
        }

        $bundleId = ! empty($data['bundle_id']) ? (int) $data['bundle_id'] : null;
        if ($bundleId !== null) {
            // Strictly enforce per-bot bundle ownership to match Rust runtime delivery (`bundle.bot_id == Some(bot.id)`)
            $allowedBundle = MediaBundle::query()
                ->where('id', $bundleId)
                ->where('bot_id', $bot->id)
                ->exists();
            if (! $allowedBundle) {
                throw ValidationException::withMessages([
                    'bundle_id' => 'فقط بسته‌های رسانه‌ای آپلودشده در همین ربات قابل اتصال به دکمه هستند.',
                ]);
            }
        }

        $url = trim((string) ($data['url'] ?? ''));
        if ($data['node_type'] === 'url' && (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^(https?://|tg://)#i', $url))) {
            throw ValidationException::withMessages([
                'url' => 'آدرس لینک باید معتبر و با http://، https:// یا tg:// باشد.',
            ]);
        }
        if (in_array($data['node_type'], ['rss', 'api'], true) && ! $feeds->isSafePublicUrl($url)) {
            throw ValidationException::withMessages([
                'url' => 'آدرس RSS / API باید یک نشانی عمومی معتبر http(s) باشد.',
            ]);
        }

        $trigger = trim((string) ($data['trigger_value'] ?? ''));
        if ($data['node_type'] === 'command') {
            $trigger = strtolower(ltrim($trigger, '/'));
            if (! preg_match('/^[a-z0-9_]{1,32}$/', $trigger) || in_array($trigger, ['start', 'coins'], true)) {
                throw ValidationException::withMessages([
                    'trigger_value' => 'نام دستور باید انگلیسی بدون / و غیر از start و coins باشد.',
                ]);
            }
        }

        $existingPayload = ($editingNode && is_array($editingNode->payload_json)) ? $editingNode->payload_json : [];
        $payload = array_filter([
            'scope' => $data['payload_scope'] ?? ($existingPayload['scope'] ?? null),
            'metric' => $data['payload_metric'] ?? ($existingPayload['metric'] ?? null),
            'delta' => isset($data['payload_delta']) ? (int) $data['payload_delta'] : ($existingPayload['delta'] ?? null),
            'action' => $data['payload_utility'] ?? ($existingPayload['action'] ?? null),
            'ai_model' => $data['node_type'] === 'ai_chat' ? ($data['ai_model'] ?? ($existingPayload['ai_model'] ?? 'gemini-4-hydrogen')) : null,
            'ai_system_prompt' => $data['node_type'] === 'ai_chat' ? trim((string) ($data['ai_system_prompt'] ?? ($existingPayload['ai_system_prompt'] ?? ''))) : null,
            'ai_max_tokens' => $data['node_type'] === 'ai_chat' ? (int) ($data['ai_max_tokens'] ?? ($existingPayload['ai_max_tokens'] ?? 900)) : null,
            'ai_turn_cost' => $data['node_type'] === 'ai_chat' ? (int) ($data['ai_turn_cost'] ?? ($existingPayload['ai_turn_cost'] ?? 0)) : null,
            'ai_single_turn' => $data['node_type'] === 'ai_chat' && $request->boolean('ai_single_turn') ? true : null,
        ], fn ($v) => $v !== null && $v !== '');

        return [
            'parent_id' => $parentId,
            'title' => trim($data['title']),
            'node_type' => $data['node_type'],
            'display_mode' => $data['display_mode'],
            'trigger_value' => $trigger !== '' ? $trigger : null,
            'response_text' => $data['response_text'] ?? null,
            'bundle_id' => $bundleId,
            'url' => $url !== '' ? $url : null,
            'payload_json' => $payload !== [] ? $payload : null,
            'required_channel' => ! empty($data['required_channel']) ? trim($data['required_channel']) : null,
            'coin_cost' => (int) ($data['coin_cost'] ?? 0),
            'max_clicks' => ! empty($data['max_clicks']) ? (int) $data['max_clicks'] : null,
            'expires_at' => $data['expires_at'] ?? null,
            'lock_code' => ! empty($data['lock_code']) ? trim($data['lock_code']) : null,
            'auto_edit' => $request->boolean('auto_edit'),
            'row_order' => (int) ($data['row_order'] ?? 0),
            'col_order' => (int) ($data['col_order'] ?? 0),
        ];
    }

    private function isDescendantNode(int $botId, int $ancestorId, int $candidateId): bool
    {
        $nodes = BotNode::query()->where('bot_id', $botId)->pluck('parent_id', 'id');
        $cur = $candidateId;
        $guard = 0;
        while ($cur && $guard++ < 50) {
            $p = $nodes[$cur] ?? null;
            if ($p === $ancestorId) {
                return true;
            }
            $cur = (int) $p;
        }

        return false;
    }

    public function storeLock(Request $request, ManagedBot $bot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'channel_identifier' => ['required', 'string', 'max:120'],
            'invite_link' => ['nullable', 'url:http,https', 'max:500'],
        ]);

        $id = trim($data['channel_identifier']);
        LockChannel::query()->create([
            'bot_id' => $bot->id,
            'channel_identifier' => $id,
            'invite_link' => $data['invite_link'] ?? null,
            'kind' => str_starts_with($id, '@') ? 'public' : 'private',
            'is_active' => true,
        ]);

        return back()->with('status', "قفل کانال {$id} به ربات اضافه شد.");
    }

    public function destroyLock(Request $request, ManagedBot $bot, LockChannel $lock): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($lock->bot_id === $bot->id, 403);
        $lock->delete();

        return back()->with('status', 'قفل کانال حذف شد.');
    }

    public function storeBundle(Request $request, ManagedBot $bot, MediaManagementService $mediaMgmt): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $maxKb = max(1, (int) config('hajibot.site.web_upload_max_mb', 50)) * 1024;
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:2000'],
            'password' => ['nullable', 'string', 'max:32'],
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['required', 'file', "max:{$maxKb}"],
        ]);

        $bundle = $mediaMgmt->createWebBundle($request->user(), [
            'title' => $data['title'] ?? null,
            'caption' => $data['caption'] ?? null,
            'password' => $data['password'] ?? null,
            'bot_id' => $bot->id,
            'is_public' => false,
        ], $request->file('files', []));

        return back()->with('status', "فایل {$bundle->code} در این ربات ذخیره شد؛ اکنون می‌توانید آن را به دکمه‌ها متصل کنید.");
    }

    public function importBlueprint(Request $request, ManagedBot $bot, MultiBotService $multiBot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'blueprint_input' => ['required', 'string', 'max:65000'],
        ]);

        $raw = trim($data['blueprint_input']);
        $blueprint = json_decode($raw, true);

        if (! is_array($blueprint)) {
            $sourceBot = ManagedBot::query()->where('blueprint_code', $raw)->first();
            if (! $sourceBot) {
                return back()->withErrors(['blueprint_input' => 'کد رونوشت یا JSON واردشده معتبر نیست.']);
            }
            $user = $request->user();
            $canClone = (int) $sourceBot->owner_id === (int) $user->id
                || $user->isOwner()
                || (bool) $sourceBot->setting('allow_blueprint_share', false);
            if (! $canClone) {
                return back()->withErrors(['blueprint_input' => 'کد رونوشت این ربات خصوصی است و اجازه اشتراک‌گذاری عمومی ندارد.']);
            }
            $blueprint = $multiBot->exportBlueprint($sourceBot);
        }

        $imported = $multiBot->importBlueprint($bot, $blueprint);

        return back()->with('status', "کد رونوشت با موفقیت وارد شد ({$imported} گره منو جایگزین گردید).");
    }

    public function listForSale(Request $request, ManagedBot $bot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'deal_type' => ['nullable', 'in:coins,free,negotiable,barter'],
            'price_coins' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'price_toman' => ['nullable', 'integer', 'min:0', 'max:500000000'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $dealType = $data['deal_type'] ?? 'coins';
        $priceCoins = $dealType === 'coins' ? max(1, (int) ($data['price_coins'] ?? 50)) : 0;

        BotListing::query()->updateOrCreate(
            ['bot_id' => $bot->id, 'seller_id' => $request->user()->id, 'listing_type' => 'bot', 'status' => 'active'],
            [
                'title' => 'ربات '.$bot->name.' (@'.$bot->username.')',
                'description' => $data['description'] ?: 'ربات آماده همراه با منوها و تنظیمات کامل در '.config('hajibot.site.name', 'حاجی کریتور'),
                'deal_type' => $dealType,
                'price_coins' => $priceCoins,
                'price_toman' => (int) ($data['price_toman'] ?? 0),
            ]
        );

        return back()->with('status', 'ربات شما با موفقیت در فروشگاه سایت برای فروش ثبت شد.');
    }

    public function updateModeration(Request $request, ManagedBot $bot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'max_warns' => ['nullable', 'integer', 'min:1', 'max:20'],
            'warn_action' => ['nullable', 'in:mute,ban'],
            'warn_mute_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'group_welcome_text' => ['nullable', 'string', 'max:1000'],
            'group_autodel_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'message_autodel_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'min_withdraw' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'default_search_channel' => ['nullable', 'string', 'max:100'],
            'captcha_prompt' => ['nullable', 'string', 'max:500'],
            'phone_prompt' => ['nullable', 'string', 'max:500'],
        ]);

        $settings = $bot->settings ?? [];
        $settings['captcha_enabled'] = $request->boolean('captcha_enabled');
        $settings['phone_lock_enabled'] = $request->boolean('phone_lock_enabled');
        $settings['phone_iran_only'] = $request->boolean('phone_iran_only');
        $settings['anti_link'] = $request->boolean('anti_link');
        $settings['anti_username'] = $request->boolean('anti_username');
        $settings['anti_forward'] = $request->boolean('anti_forward');
        $settings['word_filter_enabled'] = $request->boolean('word_filter_enabled');
        $settings['group_welcome_enabled'] = $request->boolean('group_welcome_enabled');
        $settings['leave_groups'] = $request->boolean('leave_groups');
        if ($request->filled('captcha_style')) {
            $settings['captcha_style'] = in_array($request->input('captcha_style'), ['2', 'math'], true) ? '2' : '1';
        }
        $settings['max_warns'] = (int) ($data['max_warns'] ?? 3);
        $settings['warn_action'] = $data['warn_action'] ?? 'mute';
        $settings['warn_mute_hours'] = (int) ($data['warn_mute_hours'] ?? 24);
        $settings['group_welcome_text'] = $data['group_welcome_text'] ?? '🌹 سلام {NAME} عزیز، به گروه خوش آمدید!';
        $settings['group_autodel_seconds'] = (int) ($data['group_autodel_seconds'] ?? 0);
        $settings['message_autodel_seconds'] = (int) ($data['message_autodel_seconds'] ?? 0);
        $settings['min_withdraw'] = (int) ($data['min_withdraw'] ?? 50);
        $settings['default_search_channel'] = ltrim(trim((string) ($data['default_search_channel'] ?? '')), '@ ');
        if ($request->has('captcha_prompt')) {
            $capPrompt = trim((string) ($data['captcha_prompt'] ?? ''));
            if ($capPrompt === '') {
                unset($settings['captcha_prompt']);
            } else {
                $settings['captcha_prompt'] = $capPrompt;
            }
        }
        if ($request->has('phone_prompt')) {
            $phPrompt = trim((string) ($data['phone_prompt'] ?? ''));
            if ($phPrompt === '') {
                unset($settings['phone_prompt']);
            } else {
                $settings['phone_prompt'] = $phPrompt;
            }
        }

        $bot->settings = $settings;
        $bot->save();

        return back()->with('status', 'تنظیمات امنیت، مدیریت گروه و تایمرهای ربات ذخیره شدند.');
    }

    public function storeTextRule(Request $request, ManagedBot $bot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'rule_type' => ['required', 'in:replace,filter'],
            'pattern' => ['required', 'string', 'max:200'],
            'replacement' => ['nullable', 'string', 'max:500'],
        ]);

        BotTextRule::query()->create([
            'bot_id' => $bot->id,
            'rule_type' => $data['rule_type'],
            'pattern' => trim($data['pattern']),
            'replacement' => $data['rule_type'] === 'replace' ? (string) ($data['replacement'] ?? '') : null,
            'is_active' => true,
        ]);

        return back()->with('status', 'قانون متن / فیلتر کلمه اضافه شد.');
    }

    public function destroyTextRule(Request $request, ManagedBot $bot, BotTextRule $rule): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($rule->bot_id === $bot->id, 403);
        $rule->delete();

        return back()->with('status', 'قانون حذف شد.');
    }

    public function storeKvEntry(Request $request, ManagedBot $bot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'scope' => ['required', 'in:global,member,score'],
            'key' => ['required', 'regex:/^[A-Za-z0-9_]{1,64}$/'],
            'bot_member_id' => ['nullable', 'integer'],
            'value' => ['nullable', 'string', 'max:2000'],
            'numeric_value' => ['nullable', 'integer', 'min:-1000000000', 'max:1000000000'],
        ]);

        $scope = $data['scope'];
        $memberId = null;
        if ($scope !== 'global') {
            $rawMemberId = ! empty($data['bot_member_id']) ? (int) $data['bot_member_id'] : null;
            if ($rawMemberId !== null) {
                $member = BotMember::query()
                    ->where('bot_id', $bot->id)
                    ->where('id', $rawMemberId)
                    ->first();
                if (! $member) {
                    return back()->withErrors(['bot_member_id' => 'عضو انتخاب‌شده به این ربات تعلق ندارد.']);
                }
                $memberId = $member->id;
            } else {
                // Global default row when no specific member is selected
                $scope = 'global';
            }
        }

        $key = strtoupper($data['key']);
        BotKvEntry::query()->updateOrCreate(
            [
                'bot_id' => $bot->id,
                'scope' => $scope,
                'key' => $key,
                'member_scope_key' => $memberId ?? 0,
            ],
            [
                'bot_member_id' => $memberId,
                'value' => $data['value'] ?? '',
                'numeric_value' => (int) ($data['numeric_value'] ?? 0),
            ]
        );

        return back()->with('status', "کلید دیتابیس {$key} ({$scope}) ذخیره شد.");
    }

    public function destroyKvEntry(Request $request, ManagedBot $bot, BotKvEntry $entry): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($entry->bot_id === $bot->id, 403);
        $entry->delete();

        return back()->with('status', 'رکورد دیتابیس حذف شد.');
    }

    public function decideClaim(Request $request, ManagedBot $bot, AirdropClaim $claim): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($claim->bot_id === $bot->id, 403);

        $data = $request->validate([
            'decision' => ['required', 'in:paid,rejected'],
            'tx_hash' => ['nullable', 'string', 'max:180'],
        ]);

        DB::transaction(function () use ($claim, $data): void {
            /** @var AirdropClaim $locked */
            $locked = AirdropClaim::query()->lockForUpdate()->findOrFail($claim->id);
            if ($locked->status !== 'pending') {
                return;
            }
            $locked->status = $data['decision'];
            $locked->tx_hash = $data['tx_hash'] ?? null;
            $locked->processed_at = now();
            $locked->save();

            if ($data['decision'] === 'rejected' && $locked->bot_member_id) {
                $member = BotMember::query()->lockForUpdate()->find($locked->bot_member_id);
                if ($member) {
                    $member->coins += $locked->amount;
                    $member->save();
                }
            }
        });

        return back()->with('status', 'وضعیت درخواست برداشت بروزرسانی شد.');
    }

    public function syncTelegram(Request $request, ManagedBot $bot, MultiBotService $multiBot): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        $wh = $multiBot->syncWebhook($bot);
        $cmd = $multiBot->syncCommands($bot);

        return back()->with(
            $wh['ok'] ? 'status' : 'error',
            $wh['ok'] ? 'وب‌هوک و لیست دستورات در سرور تلگرام همگام‌سازی شدند.' : ('همگام‌سازی ناموفق بود: '.$wh['description'])
        );
    }

    public function simulator(Request $request, ManagedBot $bot): View
    {
        $this->authorizeBot($request, $bot);

        $nodes = $bot->nodes()->active()->whereIn('node_type', ['command', 'keyword', 'submenu', 'message', 'coins', 'wheel', 'ai_chat'])->get();
        $member = BotMember::query()->where('bot_id', $bot->id)->where('user_telegram_id', self::STUDIO_SIM_TG_ID)->first();
        $canLive = ! $bot->is_sandbox && ! empty($bot->bot_token) && (int) ($request->user()->telegram_id ?? 0) > 0;

        return view('web.studio.simulator', [
            'bot' => $bot,
            'nodes' => $nodes,
            'member' => $member,
            'canLive' => $canLive,
        ]);
    }

    public function simulatorDispatch(
        Request $request,
        ManagedBot $bot,
        RustEngineClient $engine
    ): JsonResponse {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'mode' => ['required', 'in:sandbox,live'],
            'dry_run' => ['nullable', 'boolean'],
            'input_type' => ['required', 'in:text,callback,contact'],
            'text' => ['nullable', 'string', 'max:4000'],
            'callback_data' => ['nullable', 'string', 'max:255'],
            'phone_number' => ['nullable', 'string', 'max:32'],
            'fake_join' => ['nullable', 'in:member,left'],
        ]);

        $mode = $data['mode'];

        if ($mode === 'live' && ($bot->is_sandbox || empty($bot->bot_token))) {
            return response()->json(['ok' => false, 'error' => 'این ربات در حالت شبیه‌ساز است و توکن واقعی ندارد.'], 422);
        }

        $tgId = $mode === 'live'
            ? (int) $request->user()->telegram_id
            : self::STUDIO_SIM_TG_ID;
        if ($tgId <= 0) {
            return response()->json(['ok' => false, 'error' => 'آیدی تلگرام حساب شما مشخص نیست (با /weblogin یا ویجت وارد شوید).'], 422);
        }

        $firstName = $request->user()->name ?: 'تستر';
        $updId = random_int(8000000, 9999999);
        $msgId = random_int(1000, 999999);
        $from = ['id' => $tgId, 'first_name' => $firstName, 'username' => $request->user()->telegram_username ?: 'studio_user'];

        $update = match ($data['input_type']) {
            'callback' => [
                'update_id' => $updId,
                'callback_query' => [
                    'id' => 'cb_'.$updId,
                    'from' => $from,
                    'message' => ['message_id' => $msgId, 'chat' => ['id' => $tgId, 'type' => 'private']],
                    'data' => (string) ($data['callback_data'] ?? ''),
                ],
            ],
            'contact' => [
                'update_id' => $updId,
                'message' => [
                    'message_id' => $msgId,
                    'from' => $from,
                    'chat' => ['id' => $tgId, 'type' => 'private'],
                    'contact' => [
                        'phone_number' => (string) ($data['phone_number'] ?: '+989121234567'),
                        'first_name' => $firstName,
                        'user_id' => $tgId,
                    ],
                ],
            ],
            default => [
                'update_id' => $updId,
                'message' => [
                    'message_id' => $msgId,
                    'from' => $from,
                    'chat' => ['id' => $tgId, 'type' => 'private'],
                    'text' => (string) ($data['text'] ?? '/start'),
                ],
            ],
        };

        $dryRun = $request->boolean('dry_run');
        if (! $dryRun) {
            BotMember::query()->firstOrCreate(
                ['bot_id' => $bot->id, 'user_telegram_id' => $tgId],
                ['name' => $firstName, 'coins' => (int) $bot->setting('coin_welcome', 20)]
            );
        }

        $res = $engine->simulateChild($bot->id, $mode, (string) ($data['fake_join'] ?? 'member'), $tgId, $update, $dryRun);
        if (empty($res['ok'])) {
            return response()->json($res, 502);
        }

        return response()->json($res);
    }

    public function simulatorReset(Request $request, ManagedBot $bot): JsonResponse
    {
        $this->authorizeBot($request, $bot);
        BotMember::query()
            ->where('bot_id', $bot->id)
            ->where('user_telegram_id', self::STUDIO_SIM_TG_ID)
            ->update([
                'step' => null,
                'step_payload' => null,
                'current_menu_id' => null,
                'phone_verified_at' => null,
                'captcha_verified_at' => null,
                'warns_count' => 0,
                'is_banned' => false,
            ]);

        return response()->json(['ok' => true]);
    }

    public function adjustMember(Request $request, ManagedBot $bot, BotMember $member): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($member->bot_id === $bot->id, 403);

        $data = $request->validate([
            'coin_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'score_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'toggle_ban' => ['nullable', 'boolean'],
        ]);

        DB::transaction(function () use ($request, $member, $data): void {
            /** @var BotMember $locked */
            $locked = BotMember::query()->lockForUpdate()->findOrFail($member->id);
            if ($request->boolean('toggle_ban')) {
                $locked->is_banned = ! $locked->is_banned;
            }
            if (! empty($data['coin_delta'])) {
                $locked->coins = max(0, $locked->coins + (int) $data['coin_delta']);
            }
            if (! empty($data['score_delta'])) {
                $locked->score = max(0, $locked->score + (int) $data['score_delta']);
            }
            $locked->save();
        });

        return back()->with('status', "اطلاعات عضو «{$member->name}» به‌روزرسانی شد.");
    }

    public function sendBroadcast(Request $request, ManagedBot $bot, RustEngineClient $engine): RedirectResponse
    {
        $this->authorizeBot($request, $bot);

        $data = $request->validate([
            'audience' => ['required', 'in:all,verified,with_coins'],
            'message_text' => ['required', 'string', 'min:2', 'max:4000'],
            'button_text' => ['nullable', 'string', 'max:80'],
            'button_url' => ['nullable', 'url', 'max:500'],
        ]);

        $buttonUrl = trim((string) ($data['button_url'] ?? ''));
        $buttonText = trim((string) ($data['button_text'] ?? ''));
        if ($buttonUrl !== '' && ! preg_match('#^(https?://|tg://)#i', $buttonUrl)) {
            return back()->withErrors(['button_url' => 'لینک دکمه باید با http://، https:// یا tg:// شروع شود.']);
        }

        $query = $bot->members()->where('is_banned', false);
        if ($data['audience'] === 'verified') {
            $query->where(fn ($q) => $q->whereNotNull('phone_verified_at')->orWhereNotNull('captcha_verified_at'));
        } elseif ($data['audience'] === 'with_coins') {
            $query->where('coins', '>', 0);
        }

        $total = $query->count();
        $isLive = ! $bot->is_sandbox && ! empty($bot->bot_token);

        $status = ! $isLive ? 'sandbox' : ($total === 0 ? 'completed' : 'pending');

        $broadcast = BotBroadcast::query()->create([
            'bot_id' => $bot->id,
            'audience' => $data['audience'],
            'message_text' => $data['message_text'],
            'button_text' => $buttonText !== '' ? $buttonText : null,
            'button_url' => $buttonUrl !== '' ? $buttonUrl : null,
            'last_member_id' => 0,
            'total_targets' => $total,
            'ok_count' => $isLive ? 0 : $total,
            'fail_count' => 0,
            'status' => $status,
            'started_at' => $status === 'completed' ? now() : null,
            'finished_at' => $status === 'completed' ? now() : null,
        ]);

        if ($isLive && $total > 0) {
            $engine->triggerChildBroadcast($broadcast->id);
        }

        return back()->with(
            'status',
            $isLive
                ? ($total > 0 ? "ارسال همگانی #{$broadcast->id} برای {$total} عضو در صف موتور Rust قرار گرفت." : 'عضوی مطابق فیلتر انتخابی برای ارسال وجود نداشت.')
                : "ارسال همگانی در حالت آزمایشی ثبت شد ({$total} عضو هدف)."
        );
    }

    public function broadcastStatus(Request $request, ManagedBot $bot, BotBroadcast $broadcast): JsonResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless((int) $broadcast->bot_id === (int) $bot->id, 403);

        return response()->json([
            'id' => $broadcast->id,
            'status' => $broadcast->status,
            'status_label' => $broadcast->statusLabel(),
            'ok_count' => $broadcast->ok_count,
            'fail_count' => $broadcast->fail_count,
            'total_targets' => $broadcast->total_targets,
            'percent' => $broadcast->progressPercent(),
        ]);
    }

    public function replySupport(Request $request, ManagedBot $bot, BotSupportMessage $message, TelegramClient $tg): RedirectResponse
    {
        $this->authorizeBot($request, $bot);
        abort_unless($message->bot_id === $bot->id, 403);

        $data = $request->validate([
            'reply_text' => ['required', 'string', 'min:1', 'max:3500'],
        ]);

        $message->is_read = true;
        $message->replied_at = now();
        $message->save();

        BotSupportMessage::query()->create([
            'bot_id' => $bot->id,
            'bot_member_id' => $message->bot_member_id,
            'sender_role' => 'owner',
            'body' => trim($data['reply_text']),
            'is_read' => true,
            'replied_at' => now(),
        ]);

        $delivered = false;
        if (! $bot->is_sandbox && ! empty($bot->bot_token) && $message->member) {
            $safeBotName = TelegramClient::escapeHtml((string) $bot->name);
            $safeReply = TelegramClient::escapeHtml(trim($data['reply_text']));
            $res = $tg->withToken($bot->bot_token, fn (TelegramClient $client) => $client->sendMessage(
                "💬 <b>پاسخ پشتیبانی {$safeBotName}:</b>\n\n{$safeReply}",
                null,
                null,
                $message->member->user_telegram_id
            ));
            $delivered = (bool) ($res && ! empty($res['ok']));
        }

        return back()->with(
            'status',
            $delivered
                ? 'پاسخ ثبت شد و مستقیماً به تلگرام عضو ارسال گردید.'
                : 'پاسخ در صندوق پشتیبانی ربات ثبت شد.'
        );
    }

    private function authorizeBot(Request $request, ManagedBot $bot): void
    {
        $user = $request->user();
        abort_unless($user && ($bot->owner_id === $user->id || $user->isOwner()), 403, 'شما مالک این ربات نیستید.');
    }
}
