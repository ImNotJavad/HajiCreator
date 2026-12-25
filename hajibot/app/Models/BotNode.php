<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class BotNode extends Model
{
    protected static function booted(): void
    {
        $flush = static function (self $node): void {
            if ($node->bot_id) {
                Cache::forget('hb.bot.nodes.'.$node->bot_id);
                app(RustEngineClient::class)->invalidateAfterCommit(null, (int) $node->bot_id);
            }
        };
        static::saved($flush);
        static::deleted($flush);
    }

    /**
     * @return Collection<int, self>
     */
    public static function activeForBotCached(int $botId): Collection
    {
        return Cache::remember(
            'hb.bot.nodes.'.$botId,
            now()->addMinutes(5),
            fn (): Collection => self::query()
                ->where('bot_id', $botId)
                ->active()
                ->orderBy('row_order')
                ->orderBy('col_order')
                ->orderBy('id')
                ->get()
        );
    }

    protected $fillable = [
        'bot_id',
        'parent_id',
        'title',
        'node_type',
        'display_mode',
        'trigger_value',
        'response_text',
        'bundle_id',
        'url',
        'payload_json',
        'required_channel',
        'coin_cost',
        'max_clicks',
        'clicks_count',
        'expires_at',
        'lock_code',
        'auto_edit',
        'row_order',
        'col_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'parent_id' => 'integer',
            'bundle_id' => 'integer',
            'payload_json' => 'array',
            'coin_cost' => 'integer',
            'max_clicks' => 'integer',
            'clicks_count' => 'integer',
            'expires_at' => 'datetime',
            'auto_edit' => 'boolean',
            'row_order' => 'integer',
            'col_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('row_order')->orderBy('col_order')->orderBy('id');
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(MediaBundle::class, 'bundle_id');
    }

    public function typeLabel(): string
    {
        return match ($this->node_type) {
            'submenu' => 'زیرمنو',
            'bundle' => 'ارسال فایل',
            'url' => 'لینک',
            'command' => 'دستور /',
            'keyword' => 'کلیدواژه',
            'coins' => 'کیف پول سکه',
            'wheel' => 'گردونه شانس',
            'support' => 'پشتیبانی',
            'rss' => 'خبرخوان RSS',
            'api' => 'وب‌سرویس API',
            'leaderboard' => 'برترین‌ها (Leaderboard)',
            'chart' => 'نمودار آمار ربات',
            'channel_search' => 'جستجو در کانال تلگرام',
            'utility' => 'ابزارهای هوشمند',
            'wallet' => 'ثبت کیف پول (ایردراپ)',
            'withdraw' => 'درخواست برداشت (ایردراپ)',
            'db_inc' => 'ثبت/افزایش امتیاز دیتابیس',
            'ai_chat' => 'دستیار هوشمند (AI)',
            default => 'پیام متنی',
        };
    }
}
