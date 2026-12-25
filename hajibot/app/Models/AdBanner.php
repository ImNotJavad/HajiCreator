<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AdBanner extends Model
{
    protected $fillable = [
        'kind',
        'telegram_chat_id',
        'telegram_message_id',
        'title',
        'text',
        'image_path',
        'target_url',
        'position',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'telegram_chat_id' => 'integer',
            'telegram_message_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        $flush = static function (): void {
            app(RustEngineClient::class)->invalidateAfterCommit('master');
        };
        static::saved($flush);
        static::deleted($flush);
    }

    public function scopeActiveAt(Builder $query, string $position): Builder
    {
        return $query->where('is_active', true)->where('position', $position);
    }

    public function safeTargetUrl(): ?string
    {
        $url = trim((string) ($this->target_url ?? ''));
        if ($url === '') {
            return null;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }
}
