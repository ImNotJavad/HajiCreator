<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BotSupportMessage extends Model
{
    protected $fillable = [
        'bot_id',
        'bot_member_id',
        'sender_role',
        'body',
        'is_read',
        'replied_at',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'bot_member_id' => 'integer',
            'is_read' => 'boolean',
            'replied_at' => 'datetime',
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
