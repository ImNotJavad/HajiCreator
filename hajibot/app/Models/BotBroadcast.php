<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BotBroadcast extends Model
{
    protected $fillable = [
        'bot_id',
        'audience',
        'message_text',
        'button_text',
        'button_url',
        'last_member_id',
        'total_targets',
        'ok_count',
        'fail_count',
        'status',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'last_member_id' => 'integer',
            'total_targets' => 'integer',
            'ok_count' => 'integer',
            'fail_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }

    public function audienceLabel(): string
    {
        return match ($this->audience) {
            'verified' => 'اعضای تاییدشده (شماره/کپچا)',
            'with_coins' => 'اعضای دارای سکه',
            default => 'همه اعضای فعال',
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'در صف ارسال',
            'running' => 'در حال ارسال',
            'completed' => 'تکمیل شده',
            'failed' => 'ناموفق',
            'cancelled' => 'لغو شده',
            'sandbox' => 'آزمایشی',
            default => (string) $this->status,
        };
    }

    public function progressPercent(): int
    {
        if ($this->total_targets <= 0) {
            return $this->status === 'completed' ? 100 : 0;
        }

        return min(100, (int) round((($this->ok_count + $this->fail_count) / $this->total_targets) * 100));
    }
}
