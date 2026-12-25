<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BotListing extends Model
{
    protected $fillable = [
        'seller_id',
        'bot_id',
        'bundle_id',
        'title',
        'description',
        'price_coins',
        'price_toman',
        'listing_type',
        'deal_type',
        'status',
        'buyer_id',
        'sold_at',
    ];

    protected function casts(): array
    {
        return [
            'seller_id' => 'integer',
            'bot_id' => 'integer',
            'bundle_id' => 'integer',
            'buyer_id' => 'integer',
            'price_coins' => 'integer',
            'price_toman' => 'integer',
            'sold_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(MediaBundle::class, 'bundle_id');
    }

    public function dealLabel(): string
    {
        return match ($this->deal_type) {
            'free' => 'واگذاری رایگان',
            'negotiable' => 'توافقی',
            'barter' => 'فقط معاوضه',
            default => number_format($this->price_coins).' سکه',
        };
    }
}
