<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class ManagedBot extends Model
{
    protected $fillable = [
        'uuid',
        'name',
        'username',
        'bot_token',
        'template_slug',
        'is_active',
        'is_sandbox',
        'welcome_text',
        'fallback_text',
        'settings',
        'blueprint_code',
    ];

    protected $hidden = [
        'bot_token',
        'token_hash',
        'webhook_secret',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'bot_token' => 'encrypted',
            'is_active' => 'boolean',
            'is_sandbox' => 'boolean',
            'settings' => 'array',
            'members_count' => 'integer',
            'last_update_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $flush = static function (self $bot): void {
            Cache::forget('hb.locks.bot.'.$bot->id);
            Cache::forget('hb.bot.nodes.'.$bot->id);
            Cache::forget("hb.bot.rules.{$bot->id}.replace");
            Cache::forget("hb.bot.rules.{$bot->id}.filter");
            app(RustEngineClient::class)->invalidateAfterCommit(null, (int) $bot->id);
        };

        static::saved($flush);

        static::deleting(static function (self $bot): void {
            // Prevent orphan child locks, timers, bundles, and active listings across SQLite/MySQL/PG
            LockChannel::query()->where('bot_id', $bot->id)->delete();
            ScheduledDeletion::query()->where('bot_id', $bot->id)->delete();
            BotListing::query()
                ->where('bot_id', $bot->id)
                ->where('status', 'active')
                ->update(['status' => 'paused', 'bot_id' => null]);

            $bundles = MediaBundle::query()->with('items')->where('bot_id', $bot->id)->get();
            foreach ($bundles as $bundle) {
                foreach ($bundle->items as $item) {
                    if ($item->storage_path && $item->storage_disk) {
                        try {
                            Storage::disk($item->storage_disk)->delete($item->storage_path);
                        } catch (\Throwable) {
                        }
                    }
                }
                $bundle->delete();
            }
        });

        static::deleted($flush);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function nodes(): HasMany
    {
        return $this->hasMany(BotNode::class, 'bot_id')->orderBy('row_order')->orderBy('col_order')->orderBy('id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(BotMember::class, 'bot_id');
    }

    public function bundles(): HasMany
    {
        return $this->hasMany(MediaBundle::class, 'bot_id');
    }

    public function locks(): HasMany
    {
        return $this->hasMany(LockChannel::class, 'bot_id');
    }

    public function scheduledDeletions(): HasMany
    {
        return $this->hasMany(ScheduledDeletion::class, 'bot_id');
    }

    public function listings(): HasMany
    {
        return $this->hasMany(BotListing::class, 'bot_id');
    }

    public function kvEntries(): HasMany
    {
        return $this->hasMany(BotKvEntry::class, 'bot_id');
    }

    public function textRules(): HasMany
    {
        return $this->hasMany(BotTextRule::class, 'bot_id');
    }

    public function airdropClaims(): HasMany
    {
        return $this->hasMany(AirdropClaim::class, 'bot_id')->orderByDesc('id');
    }

    public function supportMessages(): HasMany
    {
        return $this->hasMany(BotSupportMessage::class, 'bot_id')->orderByDesc('id');
    }

    public function broadcasts(): HasMany
    {
        return $this->hasMany(BotBroadcast::class, 'bot_id')->orderByDesc('id');
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    public function telegramUrl(): string
    {
        return 'https://t.me/'.ltrim($this->username, '@');
    }
}
