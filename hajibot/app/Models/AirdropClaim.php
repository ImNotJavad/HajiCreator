<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AirdropClaim extends Model
{
    protected $fillable = [
        'bot_id',
        'bot_member_id',
        'wallet_address',
        'amount',
        'status',
        'tx_hash',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'bot_member_id' => 'integer',
            'amount' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(BotMember::class, 'bot_member_id');
    }
}
