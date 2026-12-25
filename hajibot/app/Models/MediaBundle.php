<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class MediaBundle extends Model
{
    protected $fillable = [
        'code',
        'title',
        'caption',
        'password',
        'max_downloads',
        'is_public',
        'is_active',
        'category_id',
        'uploaded_jalali',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'uploader_id' => 'integer',
            'bot_id' => 'integer',
            'max_downloads' => 'integer',
            'downloads_count' => 'integer',
            'likes_count' => 'integer',
            'dislikes_count' => 'integer',
            'is_public' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        $flush = static function (self $bundle): void {
            app(RustEngineClient::class)->invalidateAfterCommit(
                $bundle->bot_id ? null : 'master',
                $bundle->bot_id ? (int) $bundle->bot_id : null
            );
        };
        static::saved($flush);
        static::deleted($flush);
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('is_public', true)
            ->whereNull('bot_id');
    }

    public function hasPassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    public function isLimitReached(): bool
    {
        return $this->max_downloads > 0 && $this->downloads_count >= $this->max_downloads;
    }

    public function remainingDownloads(): ?int
    {
        if ($this->max_downloads <= 0) {
            return null;
        }

        return max(0, $this->max_downloads - $this->downloads_count);
    }

    public function displayTitle(): string
    {
        if ($this->title !== null && trim($this->title) !== '') {
            return $this->title;
        }
        if ($this->caption !== null && trim($this->caption) !== '') {
            return Str::limit(trim(strip_tags($this->caption)), 60);
        }

        return 'بسته رسانه '.$this->code;
    }

    public function items(): HasMany
    {
        return $this->hasMany(MediaItem::class, 'bundle_id')->orderBy('sort_order')->orderBy('id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }

    public function downloads(): HasMany
    {
        return $this->hasMany(MediaDownload::class, 'bundle_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MediaReaction::class, 'bundle_id');
    }

    public function bookmarks(): HasMany
    {
        return $this->hasMany(MediaBookmark::class, 'bundle_id');
    }
}
