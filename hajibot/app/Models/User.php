<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected static function booted(): void
    {
        static::deleting(static function (self $user): void {
            // Trigger ManagedBot::deleting so child bots' locks, timers, bundles, and disk files are purged cleanly
            ManagedBot::query()->where('owner_id', $user->id)->get()->each->delete();

            // Clean up any disk files attached to tickets authored by this user
            TicketMessage::query()
                ->where('sender_id', $user->id)
                ->whereNotNull('attachment_path')
                ->pluck('attachment_path')
                ->each(static function (string $path): void {
                    try {
                        Storage::disk('local')->delete($path);
                    } catch (\Throwable) {
                    }
                });
        });
    }

    public const ALL_PERMISSIONS = [
        'upload',
        'media',
        'locks',
        'ads',
        'broadcast',
        'tickets',
        'users',
        'settings',
    ];

    protected $fillable = [
        'telegram_id',
        'name',
        'telegram_username',
        'email',
        'password',
        'avatar_url',
        'joined_jalali',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'referred_by' => 'integer',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'permissions' => 'array',
            'is_banned' => 'boolean',
            'ban_until' => 'datetime',
            'flood_until' => 'datetime',
            'violations' => 'integer',
            'coins' => 'integer',
            'bot_slots' => 'integer',
        ];
    }

    public function isOwner(): bool
    {
        if ($this->role === 'owner') {
            return true;
        }
        $tgId = (int) ($this->telegram_id ?? 0);
        if ($tgId <= 0) {
            return false;
        }

        return $tgId === (int) config('hajibot.bot.owner_id', 0);
    }

    public function isAdmin(): bool
    {
        if ($this->isOwner() || $this->role === 'admin') {
            return true;
        }
        $tgId = (int) ($this->telegram_id ?? 0);

        return $tgId > 0 && in_array($tgId, (array) config('hajibot.bot.admin_ids', []), true);
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->isOwner()) {
            return true;
        }
        if (! $this->isAdmin()) {
            return false;
        }
        if ($permission === 'admins' || $permission === 'bot_power') {
            return false;
        }
        // ادمین‌های بدون فهرست محدود (مثل ادمین‌های مهاجرت‌شده از v2 یا HAJIBOT_ADMIN_IDS) دسترسی پنل بجز بخش‌های مالک را دارند
        if ($this->permissions === null) {
            return true;
        }

        return in_array($permission, $this->permissions, true);
    }

    public function isTempBanned(): bool
    {
        return $this->ban_until !== null && $this->ban_until->isFuture();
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

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(self::class, 'referred_by');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function uploadedBundles(): HasMany
    {
        return $this->hasMany(MediaBundle::class, 'uploader_id');
    }

    public function downloads(): HasMany
    {
        return $this->hasMany(MediaDownload::class);
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MediaReaction::class);
    }

    public function bookmarks(): HasMany
    {
        return $this->hasMany(MediaBookmark::class);
    }

    public function bots(): HasMany
    {
        return $this->hasMany(ManagedBot::class, 'owner_id')->orderByDesc('id');
    }

    public function listings(): HasMany
    {
        return $this->hasMany(BotListing::class, 'seller_id')->orderByDesc('id');
    }

    public function coinTransactions(): HasMany
    {
        return $this->hasMany(CoinTransaction::class)->orderByDesc('id');
    }

    public function coinOrders(): HasMany
    {
        return $this->hasMany(CoinOrder::class)->orderByDesc('id');
    }

    public function ensureReferralCode(): string
    {
        if (! empty($this->referral_code)) {
            return $this->referral_code;
        }
        $this->referral_code = 'HC'.strtoupper(bin2hex(random_bytes(3))).$this->id;
        $this->save();

        return $this->referral_code;
    }
}
