<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoinOrder extends Model
{
    protected $fillable = [
        'user_id',
        'package_name',
        'coins_amount',
        'price_toman',
        'payment_method',
        'gateway',
        'authority',
        'ref_id',
        'paid_at',
        'receipt_code',
        'note',
        'status',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'reviewed_by' => 'integer',
            'coins_amount' => 'integer',
            'price_toman' => 'integer',
            'paid_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'در انتظار بررسی',
            'approved' => 'تایید شده',
            'rejected' => 'رد شده',
            default => (string) $this->status,
        };
    }
}
