<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BotMember extends Model
{
    protected $fillable = [
        'bot_id',
        'user_telegram_id',
        'user_id',
        'name',
        'username',
        'phone',
        'phone_verified_at',
        'captcha_verified_at',
        'wallet_address',
        'role',
        'step',
        'step_payload',
        'current_menu_id',
        'coins',
        'score',
        'referrals_count',
        'referred_by_tg_id',
        'is_banned',
        'violations',
        'warns_count',
        'muted_until',
        'flood_until',
    ];

    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'user_id' => 'integer',
            'user_telegram_id' => 'integer',
            'phone_verified_at' => 'datetime',
            'captcha_verified_at' => 'datetime',
            'current_menu_id' => 'integer',
            'coins' => 'integer',
            'score' => 'integer',
            'referrals_count' => 'integer',
            'referred_by_tg_id' => 'integer',
            'is_banned' => 'boolean',
            'violations' => 'integer',
            'warns_count' => 'integer',
            'muted_until' => 'datetime',
            'flood_until' => 'datetime',
        ];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(ManagedBot::class, 'bot_id');
    }

    public function platformUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function airdropClaims(): HasMany
    {
        return $this->hasMany(AirdropClaim::class, 'bot_member_id');
    }

    public function supportMessages(): HasMany
    {
        return $this->hasMany(BotSupportMessage::class, 'bot_member_id');
    }

    public function setStep(?string $step, ?string $payload = null): void
    {
        $this->step = $step;
        $this->step_payload = $payload;
        $this->save();
    }

    public function clearStep(): void
    {
        if ($this->step !== null || $this->step_payload !== null) {
            $this->step = null;
            $this->step_payload = null;
            $this->save();
        }
    }
}
