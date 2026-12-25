<?php

namespace App\Services;

use App\Models\User;

class TextFormatter
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly TelegramClient $tg,
        private readonly JalaliDate $jalali,
    ) {}

    public function fill(string $text, ?User $user = null, ?string $firstName = null, array $extra = []): string
    {
        $rawName = $firstName ?? $user?->name ?? 'کاربر';
        $safeName = htmlspecialchars($rawName, ENT_QUOTES, 'UTF-8');
        $tgId = (string) ($user?->telegram_id ?? '');

        $replacements = array_merge([
            '{NAME}' => $safeName,
            '{DATE}' => $this->jalali->today(),
            '{TIME}' => $this->jalali->nowTime(),
            '{BOTUSER}' => $this->tg->botUsername(),
            '{ID}' => $tgId,
        ], $extra);

        return strtr($text, $replacements);
    }

    public function downloadLink(string $code, bool $useShortener = false): string
    {
        return 'https://t.me/'.$this->tg->botUsername().'?start=dl_'.rawurlencode($code);
    }

    public function stripLegacyPrefix(string $payload): string
    {
        foreach ((array) config('hajibot.bot.legacy_prefixes', ['GETFILE', 'dl_', 'get_']) as $prefix) {
            if ($prefix !== '' && str_starts_with($payload, $prefix)) {
                return substr($payload, strlen($prefix));
            }
        }

        return $payload;
    }

    /**
     * @return array{ok: bool, caption: ?string}
     */
    public function parseCaptionInput(string $text, int $maxLen = 500): array
    {
        if (mb_strlen($text) > $maxLen) {
            return ['ok' => false, 'caption' => null];
        }
        if ($text === '/skip') {
            return ['ok' => true, 'caption' => null];
        }
        if ($text === '/text') {
            $def = (string) $this->settings->raw('caption', '');

            return ['ok' => true, 'caption' => $def !== '' ? $def : null];
        }

        return ['ok' => true, 'caption' => $text];
    }

    public static function escapeCsvCell(string $val): string
    {
        $val = str_replace(["\r", "\n"], ' ', $val);
        if ($val !== '' && preg_match('/^[\s\t]*[=+\-@|]/', $val)) {
            $val = "'".$val;
        }
        if (str_contains($val, ',') || str_contains($val, '"')) {
            $val = '"'.str_replace('"', '""', $val).'"';
        }

        return $val;
    }
}
