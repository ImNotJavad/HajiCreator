<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class BotFlow extends Model
{
    public const ACTIVE_CACHE_KEY = 'hajibot.flows.active';

    protected $fillable = [
        'name',
        'trigger_type',
        'trigger_value',
        'response_text',
        'inline_buttons',
        'show_in_main_menu',
        'show_in_bot_commands',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'inline_buttons' => 'array',
            'show_in_main_menu' => 'boolean',
            'show_in_bot_commands' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        $flush = static function (): void {
            Cache::forget(self::ACTIVE_CACHE_KEY);
            app(RustEngineClient::class)->invalidateAfterCommit('master');
        };
        static::saved($flush);
        static::deleted($flush);
    }

    /**
     * @return Collection<int, self>
     */
    public static function activeCached(): Collection
    {
        return Cache::remember(
            self::ACTIVE_CACHE_KEY,
            now()->addMinutes(5),
            fn (): Collection => self::query()->active()->orderBy('sort_order')->orderBy('id')->get()
        );
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function normalizedCommand(): string
    {
        return strtolower(ltrim(trim($this->trigger_value), '/'));
    }
}
