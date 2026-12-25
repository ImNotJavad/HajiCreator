<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class ExternalFeedService
{
    private const MAX_RESPONSE_BYTES = 1_048_576;

    public function __construct(
        private readonly JalaliDate $jalali,
    ) {}

    public function isSafePublicUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            return false;
        }
        if (isset($parts['port']) && ! in_array((int) $parts['port'], [80, 443], true)) {
            return false;
        }

        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');
        if (
            $host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($host);
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records) || $records === []) {
            // Fail-closed when DNS cannot be resolved
            return false;
        }

        foreach ($records as $rec) {
            $ip = $rec['ip'] ?? ($rec['ipv6'] ?? null);
            if (! is_string($ip) || ! $this->isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            $b = array_values(unpack('C4', $packed) ?: []);
            if (count($b) !== 4) {
                return false;
            }
            [$o0, $o1, $o2] = [$b[0], $b[1], $b[2]];

            // Block CGNAT (100.64.0.0/10), 0.0.0.0/8, IETF protocol (192.0.0.0/24), 6to4 (192.88.99.0/24),
            // benchmark (198.18.0.0/15), multicast (224.0.0.0/4), and reserved (240.0.0.0/4)
            if (
                $o0 === 0
                || ($o0 === 100 && ($o1 & 0b11000000) === 64)
                || ($o0 === 192 && $o1 === 0 && $o2 === 0)
                || ($o0 === 192 && $o1 === 88 && $o2 === 99)
                || ($o0 === 198 && ($o1 & 0xFE) === 18)
                || ($o0 & 0xF0) === 224
                || $o0 >= 240
            ) {
                return false;
            }

            return true;
        }

        if (strlen($packed) === 16) {
            // IPv4-mapped (::ffff:0:0/96), IPv4-compatible (::/96), and IPv4-translated (::ffff:0:0:0/96)
            $prefix12 = substr($packed, 0, 12);
            if (
                $prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
                || $prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
                || $prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00"
            ) {
                $v4 = @inet_ntop(substr($packed, 12, 4));
                if (! is_string($v4) || ! $this->isPublicIp($v4)) {
                    return false;
                }
            }

            $seg = array_values(unpack('n8', $packed) ?: []);
            if (count($seg) !== 8) {
                return false;
            }
            if (
                ($seg[0] & 0xFE00) === 0xFC00          // Unique Local fc00::/7
                || ($seg[0] & 0xFFC0) === 0xFE80       // Link-Local fe80::/10
                || ($seg[0] & 0xFFC0) === 0xFEC0       // Site-Local fec0::/10
                || ($seg[0] & 0xFF00) === 0xFF00       // Multicast ff00::/8
                || ($seg[0] === 0x0064 && $seg[1] === 0xFF9B) // NAT64 64:ff9b::/96 & 64:ff9b:1::/48
                || ($seg[0] === 0x0100 && $seg[1] === 0x0000) // Discard 100::/64
                || ($seg[0] === 0x2001 && $seg[1] === 0x0DB8) // Documentation 2001:db8::/32
                || ($seg[0] === 0x2001 && $seg[1] === 0x0000) // Teredo 2001::/32
                || $seg[0] === 0x2002                  // 6to4 2002::/16
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{ok: bool, items?: array<int, array{title: string, link: string, date: string}>, error?: string}
     */
    public function fetchRssSummary(string $url, int $limit = 5): array
    {
        if (! $this->isSafePublicUrl($url)) {
            return ['ok' => false, 'error' => 'آدرس RSS نامعتبر یا غیرمجاز است.'];
        }

        try {
            $resp = Http::timeout(6)->connectTimeout(3)->withoutRedirecting()->get($url);
            if (! $resp->ok()) {
                return ['ok' => false, 'error' => 'خطا در دریافت فید RSS (کد '.$resp->status().').'];
            }
            $rawBody = $resp->body();
            if (strlen($rawBody) > self::MAX_RESPONSE_BYTES) {
                return ['ok' => false, 'error' => 'حجم پاسخ فید RSS بیش از حد مجاز است.'];
            }

            $prev = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($rawBody, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);

            if (! $xml) {
                return ['ok' => false, 'error' => 'ساختار XML فید معتبر نیست.'];
            }

            $items = [];
            $nodes = $xml->channel->item ?? ($xml->entry ?? []);
            foreach ($nodes as $entry) {
                $link = (string) ($entry->link['href'] ?? $entry->link ?? '');
                $items[] = [
                    'title' => trim(strip_tags((string) ($entry->title ?? 'بدون عنوان'))),
                    'link' => trim($link),
                    'date' => trim((string) ($entry->pubDate ?? $entry->updated ?? '')),
                ];
                if (count($items) >= $limit) {
                    break;
                }
            }

            return ['ok' => true, 'items' => $items];
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'عدم دسترسی موقت به فید RSS.'];
        }
    }

    /**
     * @return array{ok: bool, body?: string, error?: string}
     */
    public function fetchApiText(string $url): array
    {
        if (! $this->isSafePublicUrl($url)) {
            return ['ok' => false, 'error' => 'آدرس API نامعتبر یا غیرمجاز است.'];
        }

        try {
            $resp = Http::timeout(6)->connectTimeout(3)->withoutRedirecting()->get($url);
            if (! $resp->ok()) {
                return ['ok' => false, 'error' => 'پاسخ ناموفق از وب‌سرویس (کد '.$resp->status().').'];
            }
            $rawBody = $resp->body();
            if (strlen($rawBody) > self::MAX_RESPONSE_BYTES) {
                $rawBody = substr($rawBody, 0, self::MAX_RESPONSE_BYTES);
            }

            $json = json_decode($rawBody, true);
            if (is_array($json)) {
                $body = (string) ($json['result'] ?? ($json['message'] ?? ($json['data'] ?? json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))));
            } else {
                $body = trim(strip_tags($rawBody));
            }

            return ['ok' => true, 'body' => mb_substr($body, 0, 1800)];
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'عدم دسترسی به وب‌سرویس خارجی.'];
        }
    }

    /**
     * جستجوی پست در کانال عمومی تلگرام (پارس امن مبتنی بر کانتینر هر پست).
     *
     * @return array{ok: bool, count: int, results: array<int, array{channel: string, message_id: string, date: string, excerpt: string, url: string}>, error?: string}
     */
    public function searchTelegramChannel(string $channel, string $query): array
    {
        $cleanChannel = ltrim(trim($channel), '@ ');
        $cleanQuery = trim($query);

        if (! preg_match('/^[A-Za-z0-9_]{3,64}$/', $cleanChannel) || $cleanQuery === '') {
            return ['ok' => false, 'count' => 0, 'results' => [], 'error' => 'نام کاربری کانال و عبارت جستجو باید معتبر باشند.'];
        }

        try {
            $resp = Http::timeout(8)->connectTimeout(3)->withoutRedirecting()->get("https://t.me/s/{$cleanChannel}", ['q' => $cleanQuery]);
            if (! $resp->ok()) {
                return ['ok' => false, 'count' => 0, 'results' => [], 'error' => 'دریافت صفحه عمومی کانال ناموفق بود.'];
            }

            $html = substr($resp->body(), 0, self::MAX_RESPONSE_BYTES);
            $chunks = str_contains($html, 'tgme_widget_message_wrap')
                ? array_slice(explode('tgme_widget_message_wrap', $html), 1)
                : [$html];

            $results = [];
            foreach ($chunks as $chunk) {
                if (! preg_match('#<a class="tgme_widget_message_date" href="https://t\.me/([^/]+)/(\d+)"#', $chunk, $lm)) {
                    continue;
                }
                $msgId = $lm[2];
                $rawDate = preg_match('#<time[^>]+datetime="([^"]+)"#', $chunk, $tm) ? $tm[1] : '';
                $rawText = preg_match('#<div class="tgme_widget_message_text[^"]*"[^>]*>(.*?)</div>#s', $chunk, $xm)
                    ? trim(html_entity_decode(strip_tags($xm[1]), ENT_QUOTES, 'UTF-8'))
                    : '';

                $results[] = [
                    'channel' => $cleanChannel,
                    'message_id' => $msgId,
                    'date' => $rawDate,
                    'excerpt' => mb_substr($rawText, 0, 180),
                    'url' => "https://t.me/{$cleanChannel}/{$msgId}",
                ];
            }

            $results = array_reverse($results);

            return [
                'ok' => $results !== [],
                'count' => count($results),
                'results' => $results,
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'count' => 0, 'results' => [], 'error' => 'خطا در اتصال به صفحه عمومی تلگرام.'];
        }
    }

    /**
     * اعتبارسنجی ریاضی کد ملی ۱۰ رقمی ایران (بدون نیاز به API خارجی).
     *
     * @return array{valid: bool, normalized: string, message: string}
     */
    public function validateMeliCode(string $input): array
    {
        $digits = preg_replace('/[^0-9]/', '', $this->jalali->normalizeDigits($input)) ?? '';
        if (strlen($digits) !== 10 || preg_match('/^(\d)\1{9}$/', $digits)) {
            return ['valid' => false, 'normalized' => $digits, 'message' => '❌ کد ملی نامعتبر است (باید ۱۰ رقم معتبر و غیرتکراری باشد).'];
        }

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $digits[$i]) * (10 - $i);
        }
        $rem = $sum % 11;
        $check = (int) $digits[9];
        $valid = ($rem < 2 && $check === $rem) || ($rem >= 2 && $check === (11 - $rem));

        return [
            'valid' => $valid,
            'normalized' => $digits,
            'message' => $valid ? '✅ کد ملی از نظر الگوریتم کنترلی کاملاً معتبر است.' : '❌ رقم کنترلی کد ملی صحیح نیست.',
        ];
    }

    /**
     * تبدیل متن انگلیسی/اسم به ۵ استایل فونت زیبای یونیکد.
     *
     * @return array<string, string>
     */
    public function stylizeFont(string $text): array
    {
        $clean = trim(mb_substr($text, 0, 60));
        if ($clean === '') {
            return [];
        }

        $maps = [
            'Bold Serif' => ['A' => '𝐀', 'B' => '𝐁', 'C' => '𝐂', 'D' => '𝐃', 'E' => '𝐄', 'F' => '𝐅', 'G' => '𝐆', 'H' => '𝐇', 'I' => '𝐈', 'J' => '𝐉', 'K' => '𝐊', 'L' => '𝐋', 'M' => '𝐌', 'N' => '𝐍', 'O' => '𝐎', 'P' => '𝐏', 'Q' => '𝐐', 'R' => '𝐑', 'S' => '𝐒', 'T' => '𝐓', 'U' => '𝐔', 'V' => '𝐕', 'W' => '𝐖', 'X' => '𝐗', 'Y' => '𝐘', 'Z' => '𝐙', 'a' => '𝐚', 'b' => '𝐛', 'c' => '𝐜', 'd' => '𝐝', 'e' => '𝐞', 'f' => '𝐟', 'g' => '𝐠', 'h' => '𝐡', 'i' => '𝐢', 'j' => '𝐣', 'k' => '𝐤', 'l' => '𝐥', 'm' => '𝐦', 'n' => '𝐧', 'o' => '𝐨', 'p' => '𝐩', 'q' => '𝐪', 'r' => '𝐫', 's' => '𝐬', 't' => '𝐭', 'u' => '𝐮', 'v' => '𝐯', 'w' => '𝐰', 'x' => '𝐱', 'y' => '𝐲', 'z' => '𝐳'],
            'Script' => ['A' => '𝓐', 'B' => '𝓑', 'C' => '𝓒', 'D' => '𝓓', 'E' => '𝓔', 'F' => '𝓕', 'G' => '𝓖', 'H' => '𝓗', 'I' => '𝓘', 'J' => '𝓙', 'K' => '𝓚', 'L' => '𝓛', 'M' => '𝓜', 'N' => '𝓝', 'O' => '𝓞', 'P' => '𝓟', 'Q' => '𝓠', 'R' => '𝓡', 'S' => '𝓢', 'T' => '𝓣', 'U' => '𝓤', 'V' => '𝓥', 'W' => '𝓦', 'X' => '𝓧', 'Y' => '𝓨', 'Z' => '𝓩', 'a' => '𝓪', 'b' => '𝓫', 'c' => '𝓬', 'd' => '𝓭', 'e' => '𝓮', 'f' => '𝓯', 'g' => '𝓰', 'h' => '𝓱', 'i' => '𝓲', 'j' => '𝓳', 'k' => '𝓴', 'l' => '𝓵', 'm' => '𝓶', 'n' => '𝓷', 'o' => '𝓸', 'p' => '𝓹', 'q' => '𝓺', 'r' => '𝓻', 's' => '𝓼', 't' => '𝓽', 'u' => '𝓾', 'v' => '𝓿', 'w' => '𝔀', 'x' => '𝔁', 'y' => '𝔂', 'z' => '𝔃'],
            'Monospace' => ['A' => '𝙰', 'B' => '𝙱', 'C' => '𝙲', 'D' => '𝙳', 'E' => '𝙴', 'F' => '𝙵', 'G' => '𝙶', 'H' => '𝙷', 'I' => '𝙸', 'J' => '𝙹', 'K' => '𝙺', 'L' => '𝙻', 'M' => '𝙼', 'N' => '𝙽', 'O' => '𝙾', 'P' => '𝙿', 'Q' => '𝚀', 'R' => '𝚁', 'S' => '𝚂', 'T' => '𝚃', 'U' => '𝚄', 'V' => '𝚅', 'W' => '𝚆', 'X' => '𝚇', 'Y' => '𝚈', 'Z' => '𝚉', 'a' => '𝚊', 'b' => '𝚋', 'c' => '𝚌', 'd' => '𝚍', 'e' => '𝚎', 'f' => '𝚏', 'g' => '𝚐', 'h' => '𝚑', 'i' => '𝚒', 'j' => '𝚓', 'k' => '𝚔', 'l' => '𝚕', 'm' => '𝚖', 'n' => '𝚗', 'o' => '𝚘', 'p' => '𝚙', 'q' => '𝚚', 'r' => '𝚛', 's' => '𝚜', 't' => '𝚝', 'u' => '𝚞', 'v' => '𝚟', 'w' => '𝚠', 'x' => '𝚡', 'y' => '𝚢', 'z' => '𝚣'],
            'Circled' => ['A' => 'Ⓐ', 'B' => 'Ⓑ', 'C' => 'Ⓒ', 'D' => 'Ⓓ', 'E' => 'Ⓔ', 'F' => 'Ⓕ', 'G' => 'Ⓖ', 'H' => 'Ⓗ', 'I' => 'Ⓘ', 'J' => 'Ⓙ', 'K' => 'Ⓚ', 'L' => 'Ⓛ', 'M' => 'Ⓜ', 'N' => 'Ⓝ', 'O' => 'Ⓞ', 'P' => 'Ⓟ', 'Q' => 'Ⓠ', 'R' => 'Ⓡ', 'S' => 'Ⓢ', 'T' => 'Ⓣ', 'U' => 'Ⓤ', 'V' => 'Ⓥ', 'W' => 'Ⓦ', 'X' => 'Ⓧ', 'Y' => 'Ⓨ', 'Z' => 'Ⓩ', 'a' => 'ⓐ', 'b' => 'ⓑ', 'c' => 'ⓒ', 'd' => 'ⓓ', 'e' => 'ⓔ', 'f' => 'ⓕ', 'g' => 'ⓖ', 'h' => 'ⓗ', 'i' => 'ⓘ', 'j' => 'ⓙ', 'k' => 'ⓚ', 'l' => 'ⓛ', 'm' => 'ⓜ', 'n' => 'ⓝ', 'o' => 'ⓞ', 'p' => 'ⓟ', 'q' => 'ⓠ', 'r' => 'ⓡ', 's' => 'ⓢ', 't' => 'ⓣ', 'u' => 'ⓤ', 'v' => 'ⓥ', 'w' => 'ⓦ', 'x' => 'ⓧ', 'y' => 'ⓨ', 'z' => 'ⓩ'],
        ];

        $out = [];
        foreach ($maps as $name => $table) {
            $out[$name] = strtr($clean, $table);
        }
        $out['Framed'] = '『 '.$clean.' 』';
        $out['Starred'] = '★·.·´¯`·.·★ '.$clean.' ★·.·´¯`·.·★';

        return $out;
    }

    /**
     * تبدیل متن فینگلیش به حروف فارسی تقریبی + خروجی تمیز.
     */
    public function finglishToPersian(string $text): string
    {
        $table = [
            'sh' => 'ش', 'ch' => 'چ', 'kh' => 'خ', 'zh' => 'ژ', 'gh' => 'ق',
            'aa' => 'آ', 'oo' => 'و', 'ee' => 'ی', 'a' => 'ا', 'b' => 'ب',
            'p' => 'پ', 't' => 'ت', 's' => 'س', 'j' => 'ج', 'h' => 'ه',
            'd' => 'د', 'r' => 'ر', 'z' => 'ز', 'f' => 'ف', 'k' => 'ک',
            'g' => 'گ', 'l' => 'ل', 'm' => 'م', 'n' => 'ن', 'v' => 'و',
            'w' => 'و', 'y' => 'ی', 'i' => 'ی', 'e' => 'ه', 'o' => 'و',
            'u' => 'و', 'c' => 'س', 'q' => 'ق',
        ];

        return strtr(mb_strtolower(trim($text)), $table);
    }

    /**
     * محاسبه زمان باقی‌مانده تا عید نوروز آینده.
     *
     * @return array{target_jalali: string, days: int, hours: int, minutes: int, seconds: int}
     */
    public function eidCountdown(): array
    {
        $tz = new \DateTimeZone('Asia/Tehran');
        $now = new \DateTimeImmutable('now', $tz);
        $parts = explode('/', $this->jalali->today());
        $curYear = (int) ($parts[0] ?? 1405);
        $nextYear = $curYear + 1;

        $greg = $this->jalali->jalaliToGregorianString("{$nextYear}/01/01") ?? date('Y-m-d', strtotime('+1 year'));
        $target = new \DateTimeImmutable($greg.' 00:00:00', $tz);
        $diff = max(0, $target->getTimestamp() - $now->getTimestamp());

        return [
            'target_jalali' => "{$nextYear}/01/01",
            'days' => intdiv($diff, 86400),
            'hours' => intdiv($diff % 86400, 3600),
            'minutes' => intdiv($diff % 3600, 60),
            'seconds' => $diff % 60,
        ];
    }
}
