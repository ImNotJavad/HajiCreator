<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledDeletion extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'bot_id',
        'chat_id',
        'message_id',
        'action',
        'due_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'due_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }
}
