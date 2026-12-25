<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class BotTextRule extends Model
{
    protected static function booted(): void
    {
        $flush = static function (self $rule): void {
            if ($rule->bot_id) {
                Cache::forget("hb.bot.rules.{$rule->bot_id}.replace");
                Cache::forget("hb.bot.rules.{$rule->bot_id}.filter");
                app(RustEngineClient::class)->invalidateAfterCommit(null, (int) $rule->bot_id);
            }
        };
        static::saved($flush);
        static::deleted($flush);
    }

    /**
     * @return array<int, array{pattern: string, replacement: ?string}>
     */
    public static function activeRulesCached(int $botId, string $ruleType): array
    {
        return Cache::remember(
            "hb.bot.rules.{$botId}.{$ruleType}",
            now()->addMinutes(5),
            fn (): array => self::query()
                ->where('bot_id', $botId)
                ->where('rule_type', $ruleType)
                ->where('is_active', true)
                ->get(['pattern', 'replacement'])
                ->map(fn (self $r) => ['pattern' => (string) $r->pattern, 'replacement' => $r->replacement])
                ->all()
        );
    }

    protected $fillable = [
        'bot_id',
        'rule_type',
        'pattern',
        'replacement',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }
}
