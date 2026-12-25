<?php

namespace App\Services;

use App\Models\User;
use App\Models\WebLoginToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AuthTokenService
{
    public function __construct(
        private readonly JalaliDate $jalali,
    ) {}

    public function verifyTelegramWidgetPayload(array $data): bool
    {
        $token = (string) config('hajibot.bot.token', '');
        $hash = (string) ($data['hash'] ?? '');
        $authDate = (int) ($data['auth_date'] ?? 0);

        if ($token === '' || $hash === '' || empty($data['id'])) {
            return false;
        }
        // Strict 5-minute window prevents stale login URL replay
        if ($authDate <= 0 || abs(time() - $authDate) > 300) {
            return false;
        }

        $check = $data;
        unset($check['hash']);
        $pairs = [];
        foreach ($check as $k => $v) {
            if ($v !== null && $v !== '') {
                $pairs[] = $k.'='.$v;
            }
        }
        sort($pairs, SORT_STRING);
        $dataCheckString = implode("\n", $pairs);

        $secretKey = hash('sha256', $token, true);
        $expected = hash_hmac('sha256', $dataCheckString, $secretKey);

        if (! hash_equals($expected, strtolower($hash))) {
            return false;
        }

        // Single-use replay protection within the 10-minute cache window
        $replayKey = 'tg_widget_used:'.hash('sha256', strtolower($hash));

        return Cache::add($replayKey, true, now()->addMinutes(10));
    }

    public function findOrCreateTelegramUser(int $telegramId, string $name, ?string $username = null, ?string $avatarUrl = null): User
    {
        $user = User::query()->where('telegram_id', $telegramId)->first();
        $isConfigOwner = $telegramId > 0 && $telegramId === (int) config('hajibot.bot.owner_id', 0);
        $isConfigAdmin = ! $isConfigOwner && $telegramId > 0 && in_array($telegramId, (array) config('hajibot.bot.admin_ids', []), true);

        if (! $user) {
            $user = new User;
            $user->telegram_id = $telegramId;
            $user->name = $name !== '' ? $name : 'کاربر '.$telegramId;
            $user->telegram_username = $username;
            $user->avatar_url = $avatarUrl;
            $user->joined_jalali = $this->jalali->today();
            $user->role = $isConfigOwner ? 'owner' : ($isConfigAdmin ? 'admin' : 'user');
            $user->save();

            return $user;
        }

        $dirty = false;
        if ($name !== '' && $user->name !== $name) {
            $user->name = $name;
            $dirty = true;
        }
        if ($username !== null && $user->telegram_username !== $username) {
            $user->telegram_username = $username;
            $dirty = true;
        }
        if ($avatarUrl !== null && $user->avatar_url !== $avatarUrl) {
            $user->avatar_url = $avatarUrl;
            $dirty = true;
        }
        if ($isConfigOwner && $user->role !== 'owner') {
            $user->role = 'owner';
            $dirty = true;
        } elseif ($isConfigAdmin && $user->role === 'user') {
            $user->role = 'admin';
            $dirty = true;
        }
        if ($dirty) {
            $user->save();
        }

        return $user;
    }

    public function issueOtp(User $user): string
    {
        if (! $user->telegram_id) {
            throw new \InvalidArgumentException('کاربر شناسه تلگرام متصل ندارد.');
        }

        $code = strtoupper(bin2hex(random_bytes(4))); // 8-char hex one-time login code
        $hash = hash('sha256', $code);

        DB::transaction(function () use ($user, $hash): void {
            WebLoginToken::query()
                ->where('telegram_id', (int) $user->telegram_id)
                ->whereNull('used_at')
                ->delete();

            WebLoginToken::query()->create([
                'user_id' => $user->id,
                'telegram_id' => (int) $user->telegram_id,
                'token_hash' => $hash,
                'expires_at' => now()->addMinutes(10),
                'created_at' => now(),
            ]);
        });

        return $code;
    }

    public function consumeOtp(string $code): ?User
    {
        $normalized = strtoupper(trim($code));
        if ($normalized === '') {
            return null;
        }
        $hash = hash('sha256', $normalized);

        return DB::transaction(function () use ($hash): ?User {
            $token = WebLoginToken::query()
                ->where('token_hash', $hash)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (! $token) {
                return null;
            }

            $token->used_at = now();
            $token->save();

            return $token->user ?? User::query()->where('telegram_id', $token->telegram_id)->first();
        });
    }
}
