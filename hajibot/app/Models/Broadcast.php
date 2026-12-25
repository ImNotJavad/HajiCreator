<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Broadcast extends Model
{
    protected $fillable = [
        'created_by',
        'mode',
        'message_text',
        'from_chat_id',
        'telegram_message_id',
        'target_filter',
        'status',
        'last_user_id',
        'total_targets',
        'ok_count',
        'fail_count',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'created_by' => 'integer',
            'from_chat_id' => 'integer',
            'telegram_message_id' => 'integer',
            'last_user_id' => 'integer',
            'total_targets' => 'integer',
            'ok_count' => 'integer',
            'fail_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function processedCount(): int
    {
        return $this->ok_count + $this->fail_count;
    }

    public function progressPercent(): int
    {
        if ($this->total_targets <= 0) {
            return $this->status === 'completed' ? 100 : 0;
        }

        return min(100, (int) round(($this->processedCount() / $this->total_targets) * 100));
    }
}
