<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BotFlow;
use App\Models\LockChannel;
use App\Models\MediaBundle;
use App\Models\User;
use App\Services\JalaliDate;
use App\Services\RustEngineClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SimulatorController extends Controller
{
    public const SANDBOX_USER_TG_ID = 999000111;

    public const SANDBOX_ADMIN_TG_ID = 999000222;

    public function index(Request $request): View
    {
        $owner = $request->user();
        $flows = BotFlow::query()->active()->orderBy('sort_order')->orderBy('id')->get();
        $bundles = MediaBundle::query()->where('is_active', true)->whereNull('bot_id')->orderByDesc('id')->limit(12)->get(['id', 'code', 'title', 'password']);

        $hasToken = (string) config('hajibot.bot.token', '') !== '';
        $liveEligible = $owner && $owner->isOwner() && $hasToken && (int) ($owner->telegram_id ?? 0) > 0;

        $sandboxUser = User::query()->where('telegram_id', self::SANDBOX_USER_TG_ID)->first();

        return view('admin.simulator.index', [
            'flows' => $flows,
            'bundles' => $bundles,
            'liveEligible' => $liveEligible,
            'ownerTgId' => (int) ($owner?->telegram_id ?: config('hajibot.bot.owner_id', 0)),
            'sandboxUser' => $sandboxUser,
        ]);
    }

    public function dispatchUpdate(
        Request $request,
        RustEngineClient $engine,
        JalaliDate $jalali
    ): JsonResponse {
        $data = $request->validate([
            'mode' => ['required', 'in:sandbox,live'],
            'actor' => ['required', 'in:user,admin,owner'],
            'input_type' => ['required', 'in:text,callback,document,photo,inline_query,leave'],
            'text' => ['nullable', 'string', 'max:4000'],
            'callback_data' => ['nullable', 'string', 'max:255'],
            'fake_join' => ['nullable', 'in:member,left'],
            'media_file_id' => ['nullable', 'string', 'max:255'],
            'inline_query' => ['nullable', 'string', 'max:255'],
            'live_chat_id' => ['nullable', 'integer', 'min:1'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $mode = $data['mode'];
        $dryRun = $request->boolean('dry_run');

        if ($data['actor'] === 'owner') {
            abort_unless($request->user()->isOwner(), 403, 'شبیه‌سازی در نقش مالک فقط برای مالک سیستم مجاز است.');
        }

        if ($mode === 'live') {
            abort_unless($request->user()->isOwner(), 403, 'حالت ارسال زنده به تلگرام فقط مخصوص مالک ربات است.');
            if ((string) config('hajibot.bot.token', '') === '') {
                return response()->json(['ok' => false, 'error' => 'توکن ربات در .env تنظیم نشده است.'], 422);
            }
            $liveId = (int) ($data['live_chat_id'] ?? 0) ?: (int) ($request->user()?->telegram_id ?: config('hajibot.bot.owner_id', 0));
            if ($liveId <= 0) {
                return response()->json(['ok' => false, 'error' => 'برای ارسال زنده به تلگرام آیدی تلگرام معتبر لازم است.'], 422);
            }
            $u = User::query()->where('telegram_id', $liveId)->first();
            $tgId = $liveId;
            $firstName = $u?->name ?: 'Owner';
            $username = $u?->telegram_username ?: 'owner';
        } else {
            [$tgId, $firstName, $username] = $this->resolveActor($request, $data['actor'], $jalali, $dryRun);
        }
        if ($tgId <= 0) {
            return response()->json(['ok' => false, 'error' => 'برای حالت لایو یا مالک باید telegram_id معتبر تنظیم شده باشد.'], 422);
        }

        $update = $this->buildTelegramUpdate($tgId, $firstName, $username, $data);
        $res = $engine->simulateMaster($mode, (string) ($data['fake_join'] ?? 'member'), $tgId, $update, $dryRun);

        if (empty($res['ok'])) {
            return response()->json($res, 502);
        }

        return response()->json($res);
    }

    public function resetSandbox(Request $request): JsonResponse
    {
        $ids = array_values(array_filter([
            self::SANDBOX_USER_TG_ID,
            self::SANDBOX_ADMIN_TG_ID,
            $request->user()->isOwner() ? (int) ($request->user()->telegram_id ?: config('hajibot.bot.owner_id', 0)) : 0,
        ]));

        User::query()->whereIn('telegram_id', $ids)->update([
            'step' => null,
            'step_payload' => null,
            'ban_until' => null,
            'flood_until' => null,
            'violations' => 0,
        ]);

        // کاربر آزمایشی عادی در صورت مسدود شدن در شبیه‌ساز، آزاد شود
        User::query()->where('telegram_id', self::SANDBOX_USER_TG_ID)->update(['is_banned' => false]);

        return response()->json(['ok' => true]);
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    private function resolveActor(Request $request, string $actor, JalaliDate $jalali, bool $dryRun = false): array
    {
        if ($actor === 'owner') {
            $ownerId = (int) ($request->user()?->telegram_id ?: config('hajibot.bot.owner_id', 0));
            if ($ownerId <= 0) {
                if (app()->isProduction()) {
                    return [0, 'Owner', 'owner'];
                }
                $ownerId = 999000999;
            }
            $u = User::query()->where('telegram_id', $ownerId)->first();
            if (! $u && ! $dryRun && ! app()->isProduction()) {
                $u = new User;
                $u->telegram_id = $ownerId;
                $u->name = 'مالک تست';
                $u->telegram_username = 'owner_sim';
                $u->joined_jalali = $jalali->today();
                $u->role = 'owner';
                $u->save();
            }

            return [$ownerId, $u?->name ?: 'مالک تست', $u?->telegram_username ?: 'owner_sim'];
        }

        if ($actor === 'admin') {
            $adminId = (int) ($request->user()?->telegram_id ?: 0);
            if (app()->isProduction()) {
                // Never fall back to hardcoded sandbox ID in production (prevents creating ghost `role='user'` row for 999000222)
                if ($adminId <= 0) {
                    return [0, 'ادمین', 'admin'];
                }

                return [$adminId, $request->user()->name ?: 'ادمین', $request->user()->telegram_username ?: 'admin'];
            }
            $admin = User::query()->where('telegram_id', self::SANDBOX_ADMIN_TG_ID)->first();
            if (! $admin && ! $dryRun) {
                $admin = new User;
                $admin->telegram_id = self::SANDBOX_ADMIN_TG_ID;
                $admin->name = 'ادمین آزمایشی';
                $admin->telegram_username = 'subadmin_sim';
                $admin->joined_jalali = $jalali->today();
                $admin->role = 'admin';
                $admin->permissions = null;
                $admin->save();
            }

            return [self::SANDBOX_ADMIN_TG_ID, $admin?->name ?: 'ادمین آزمایشی', 'subadmin_sim'];
        }

        $user = User::query()->where('telegram_id', self::SANDBOX_USER_TG_ID)->first();
        if (! $user && ! $dryRun) {
            $user = new User;
            $user->telegram_id = self::SANDBOX_USER_TG_ID;
            $user->name = 'کاربر تست';
            $user->telegram_username = 'user_sim';
            $user->joined_jalali = $jalali->today();
            $user->role = 'user';
            $user->save();
        }

        return [self::SANDBOX_USER_TG_ID, $user?->name ?: 'کاربر تست', 'user_sim'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function buildTelegramUpdate(int $tgId, string $firstName, string $username, array $data): array
    {
        $updId = random_int(7000000, 9999999);
        $msgId = random_int(1000, 999999);
        $from = ['id' => $tgId, 'first_name' => $firstName, 'username' => $username];

        return match ($data['input_type']) {
            'callback' => [
                'update_id' => $updId,
                'callback_query' => [
                    'id' => 'simcb_'.$updId,
                    'from' => $from,
                    'message' => ['message_id' => $msgId, 'chat' => ['id' => $tgId, 'type' => 'private']],
                    'data' => (string) ($data['callback_data'] ?? ''),
                ],
            ],
            'inline_query' => [
                'update_id' => $updId,
                'inline_query' => [
                    'id' => 'simiq_'.$updId,
                    'from' => $from,
                    'query' => (string) ($data['inline_query'] ?? ($data['text'] ?? '')),
                ],
            ],
            'document' => [
                'update_id' => $updId,
                'message' => [
                    'message_id' => $msgId,
                    'from' => $from,
                    'chat' => ['id' => $tgId, 'type' => 'private'],
                    'document' => [
                        'file_id' => trim((string) ($data['media_file_id'] ?? '')) ?: 'SIM_DOC_'.bin2hex(random_bytes(3)),
                        'file_name' => 'demo-package.zip',
                        'file_size' => 1048576,
                    ],
                ],
            ],
            'photo' => [
                'update_id' => $updId,
                'message' => [
                    'message_id' => $msgId,
                    'from' => $from,
                    'chat' => ['id' => $tgId, 'type' => 'private'],
                    'photo' => [[
                        'file_id' => trim((string) ($data['media_file_id'] ?? '')) ?: 'SIM_PHOTO_'.bin2hex(random_bytes(3)),
                        'file_size' => 245760,
                    ]],
                ],
            ],
            'leave' => $this->buildLeaveUpdate($updId, $from),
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
    }

    /**
     * Build a realistic Telegram `chat_member` leave transition using a real active Master join lock
     * when configured (with `old_chat_member.status = 'member'` -> `new_chat_member.status = 'left'`).
     *
     * @param  array<string, mixed>  $from
     * @return array<string, mixed>
     */
    private function buildLeaveUpdate(int $updId, array $from): array
    {
        $chat = ['id' => -100777888, 'type' => 'channel', 'title' => 'کانال آزمایشی'];
        $lock = LockChannel::activeJoinLocksCached(null)->first();
        if ($lock) {
            $norm = $lock->normalizedTelegramId();
            $chat['title'] = $lock->title ?: $lock->channel_identifier;
            if (str_starts_with($norm, '@')) {
                $chat['username'] = ltrim($norm, '@');
            } elseif (preg_match('/^-?\d+$/', $norm)) {
                $chat['id'] = (int) $norm;
            }
        }

        return [
            'update_id' => $updId,
            'chat_member' => [
                'from' => ['id' => 111],
                'chat' => $chat,
                'old_chat_member' => ['user' => $from, 'status' => 'member'],
                'new_chat_member' => ['user' => $from, 'status' => 'left'],
            ],
        ];
    }
}
