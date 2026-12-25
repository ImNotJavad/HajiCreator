<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class LockChannel extends Model
{
    protected static function booted(): void
    {
        $flush = static function (self $lock): void {
            Cache::forget('hb.locks.bot.'.((int) ($lock->bot_id ?? 0)));
            app(RustEngineClient::class)->invalidateAfterCommit(
                $lock->bot_id ? null : 'master',
                $lock->bot_id ? (int) $lock->bot_id : null
            );
        };
        static::saved($flush);
        static::deleted($flush);
    }

    /**
     * @return Collection<int, self>
     */
    public static function activeJoinLocksCached(?int $botId = null): Collection
    {
        $key = 'hb.locks.bot.'.((int) ($botId ?? 0));
        /** @var Collection<int, self> $locks */
        $locks = Cache::remember(
            $key,
            now()->addMinutes(5),
            fn (): Collection => self::query()
                ->when($botId === null, fn (Builder $q) => $q->whereNull('bot_id'), fn (Builder $q) => $q->where('bot_id', $botId))
                ->whereIn('kind', ['public', 'private', 'temp'])
                ->where('is_active', true)
                ->orderBy('id')
                ->get()
        );

        return $locks->filter(fn (self $l) => $l->expires_at === null || $l->expires_at->isFuture())->values();
    }

    protected $fillable = [
        'bot_id',
        'channel_identifier',
        'title',
        'invite_link',
        'kind',
        'is_active',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }

    public function scopeJoinLocks(Builder $query, ?int $botId = null): Builder
    {
        return $query
            ->when($botId === null, fn (Builder $q) => $q->whereNull('bot_id'), fn (Builder $q) => $q->where('bot_id', $botId))
            ->whereIn('kind', ['public', 'private', 'temp'])
            ->where('is_active', true)
            ->where(function (Builder $q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    public function isNumericId(): bool
    {
        return (bool) preg_match('/^-?\d+$/', trim((string) $this->channel_identifier));
    }

    public function normalizedTelegramId(): string
    {
        $id = trim((string) $this->channel_identifier);
        if (str_starts_with($id, '@')) {
            return $id;
        }
        if (preg_match('/^-?\d+$/', $id)) {
            if (str_starts_with($id, '-')) {
                // Preserve negative group & supergroup/channel IDs (-100... or basic -123456) to match Rust
                return $id;
            }

            return '-100'.$id;
        }

        return '@'.ltrim($id, '@');
    }

    public function publicUrl(): ?string
    {
        // Aligned with Rust `haji_domain::models::LockChannel::public_url()`:
        // prefer explicit valid invite_link first, then @username / clean public username
        $inv = trim((string) ($this->invite_link ?? ''));
        if ($inv !== '' && in_array(strtolower((string) parse_url($inv, PHP_URL_SCHEME)), ['http', 'https', 'tg'], true)) {
            return $inv;
        }
        $id = trim((string) $this->channel_identifier);
        if (str_starts_with($id, '@')) {
            $uname = ltrim($id, '@');

            return $uname !== '' ? 'https://t.me/'.$uname : null;
        }
        if (! $this->isNumericId() && $id !== '' && preg_match('/^[A-Za-z0-9_]+$/', $id)) {
            return 'https://t.me/'.$id;
        }

        return null;
    }
}
