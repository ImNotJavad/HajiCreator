<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BotKvEntry extends Model
{
    protected $fillable = [
        'bot_id',
        'scope',
        'key',
        'bot_member_id',
        'member_scope_key',
        'value',
        'numeric_value',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'bot_member_id' => 'integer',
            'member_scope_key' => 'integer',
            'numeric_value' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $entry): void {
            $entry->member_scope_key = $entry->bot_member_id ? (int) $entry->bot_member_id : 0;
        });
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
