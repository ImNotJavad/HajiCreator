<?php

namespace App\Services;

use App\Models\BotSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SettingService
{
    private const CACHE_KEY = 'hajibot.settings.all';

    /** @var array<string, mixed>|null */
    private ?array $memory = null;

    public function defaults(): array
    {
        return [
            'status' => 'on',
            'start_text' => (string) config('hajibot.defaults.start_text'),
            'caption' => (string) config('hajibot.defaults.caption'),
            'caption_mode' => 'off',
            'count_caption' => 'off',
            'lefts' => (string) config('hajibot.defaults.lefts'),
            'left_active' => 'off',
            'getfile' => (string) config('hajibot.defaults.getfile'),
            'off_text' => (string) config('hajibot.defaults.off_text'),
            'join_text' => (string) config('hajibot.defaults.join_text'),
            'media_channel' => '',
            'del_mode' => 'off',
            'del_time' => '30',
            'like_active' => 'off',
            'shortlink' => config('hajibot.shortener.enabled') ? 'on' : 'off',
            'top_active' => 'on',
            'top_limit' => '20',
            'contact_active' => 'on',
            'seen_active' => 'off',
            'seen_time' => '60',
            'album' => 'off',
            'antispam' => 'off',
            'antispam_time' => '1',
            'antispam_ban' => '0',
            'inline_search' => 'on',
            'max_upload_mb' => '0',
            'ad_active' => 'no',
            'ad_pos' => 'back',
            'blocked' => '0',
            'last_cron_sender' => '0',
            'last_cron_cleaner' => '0',
            'webhook_alert_at' => '0',
            'last_backup' => '0',
            'last_stat_day' => '',
            'last_csv' => '0',
            'site_public_catalog' => 'on',
            'site_announcement' => '',
            'btn_top_label' => '🌟 بیشترین دانلودی ها 🌟',
            'btn_contact_label' => '💬 ارتباط با ما',
            'btn_site_label' => '🌐 ورود به وب‌سایت',
            'show_site_button' => 'off',
            'welcome_inline_buttons' => '[]',
            'fallback_text' => '',
            'channel_post_footer' => '',
        ];
    }

    public function all(): array
    {
        if ($this->memory !== null) {
            return $this->memory;
        }

        if (! Schema::hasTable('bot_settings')) {
            return $this->defaults();
        }

        $stored = Cache::remember(self::CACHE_KEY, now()->addMinutes(5), function (): array {
            return BotSetting::query()->pluck('value', 'key')->all();
        });

        $merged = $this->defaults();
        foreach ($stored as $k => $v) {
            if ($v !== null) {
                $merged[(string) $k] = (string) $v;
            }
        }

        return $this->memory = $merged;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();
        if (array_key_exists($key, $all) && $all[$key] !== null && $all[$key] !== '') {
            return $all[$key];
        }

        return $default ?? ($all[$key] ?? null);
    }

    public function raw(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        return (int) ($this->raw($key, $default) ?? $default);
    }

    public function is(string $key, string $onValue = 'on'): bool
    {
        return (string) ($this->raw($key, 'off') ?? 'off') === $onValue;
    }

    public function set(string $key, mixed $value): void
    {
        $this->setMany([$key => $value]);
    }

    public function setMany(array $pairs): void
    {
        DB::transaction(function () use ($pairs): void {
            $now = now();
            foreach ($pairs as $key => $value) {
                $strVal = $value === null ? null : (string) $value;
                BotSetting::query()->updateOrCreate(
                    ['key' => (string) $key],
                    ['value' => $strVal, 'updated_at' => $now]
                );
            }
        });

        $this->invalidate();
    }

    public function invalidate(): void
    {
        $this->memory = null;
        Cache::forget(self::CACHE_KEY);
        app(RustEngineClient::class)->invalidateAfterCommit('master');
    }
}
