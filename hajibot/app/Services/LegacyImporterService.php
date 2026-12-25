<?php

namespace App\Services;

use App\Models\AdBanner;
use App\Models\DailyStat;
use App\Models\LockChannel;
use App\Models\MediaBundle;
use App\Models\MediaDownload;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDO;

class LegacyImporterService
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly JalaliDate $jalali,
    ) {}

    /**
     * انتقال کامل داده‌ها از دیتابیس نسخه v2 (SQLite، MySQL یا PostgreSQL PDO) به صورت جریانی (streaming).
     *
     * @return array<string, int>
     */
    public function importFromV2Pdo(PDO $pdo): array
    {
        $counts = [
            'users' => 0,
            'admins' => 0,
            'bundles' => 0,
            'items' => 0,
            'downloads' => 0,
            'ads' => 0,
            'locks' => 0,
            'tickets' => 0,
            'stats' => 0,
            'settings' => 0,
        ];

        $hasTable = function (string $name) use ($pdo): bool {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = :n");
                $st->execute([':n' => $name]);

                return (bool) $st->fetchColumn();
            }
            if ($driver === 'pgsql') {
                $st = $pdo->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_name = :n");
                $st->execute([':n' => $name]);

                return (bool) $st->fetchColumn();
            }
            $st = $pdo->prepare('SHOW TABLES LIKE :n');
            $st->execute([':n' => $name]);

            return (bool) $st->fetchColumn();
        };

        $userMap = []; // telegram_id => new User id

        DB::transaction(function () use ($pdo, $hasTable, &$counts, &$userMap): void {
            if ($hasTable('users')) {
                $stmt = $pdo->query('SELECT * FROM users');
                while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $tgId = (int) ($row['user_id'] ?? 0);
                    if ($tgId <= 0) {
                        continue;
                    }
                    $user = User::query()->firstOrNew(['telegram_id' => $tgId]);
                    $isNew = ! $user->exists;
                    if ($isNew) {
                        $user->name = 'کاربر '.$tgId;
                    }
                    $user->step = $row['step'] ?? null;
                    $user->step_payload = $row['save'] ?? null;
                    $user->is_banned = ($row['ban'] ?? null) === 'yes';
                    $user->ban_until = ! empty($row['ban_until']) && (int) $row['ban_until'] > 0
                        ? Carbon::createFromTimestamp((int) $row['ban_until'])
                        : null;
                    $user->violations = (int) ($row['violations'] ?? 0);
                    $user->flood_until = ! empty($row['flood']) && (int) $row['flood'] > 0
                        ? Carbon::createFromTimestamp((int) $row['flood'])
                        : null;
                    $user->joined_jalali = $row['created'] ?? $this->jalali->today();
                    $user->save();
                    if (count($userMap) < 50000) {
                        $userMap[$tgId] = $user->id;
                    }
                    if ($isNew) {
                        $counts['users']++;
                    }
                }
            }

            if ($hasTable('admins')) {
                $stmt = $pdo->query('SELECT user_id FROM admins');
                while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $tgId = (int) ($row['user_id'] ?? 0);
                    if ($tgId <= 0) {
                        continue;
                    }
                    $user = User::query()->firstOrCreate(
                        ['telegram_id' => $tgId],
                        ['name' => 'ادمین '.$tgId, 'joined_jalali' => $this->jalali->today()]
                    );
                    if ($user->role === 'user') {
                        $user->role = 'admin';
                        $user->save();
                        $counts['admins']++;
                    }
                    if (count($userMap) < 50000) {
                        $userMap[$tgId] = $user->id;
                    }
                }
            }

            if ($hasTable('files')) {
                // Stream `files` ordered by (code, id) so only one bundle group is held in RAM at a time
                $flushBundleGroup = function (string $code, array $rows) use (&$counts): void {
                    if ($code === '' || $rows === []) {
                        return;
                    }
                    $first = $rows[0];
                    $bundle = MediaBundle::query()->firstOrNew(['code' => $code]);
                    $isNewBundle = ! $bundle->exists;
                    if ($isNewBundle) {
                        $rawPw = (string) ($first['password'] ?? '');
                        $bundle->caption = $first['caption'] ?? null;
                        $bundle->password = $rawPw !== '' ? $this->hashLegacyPassword($rawPw) : null;
                        $bundle->max_downloads = (int) ($first['max_dl'] ?? 0);
                        $bundle->downloads_count = (int) ($first['downloads'] ?? 0);
                        $bundle->likes_count = (int) ($first['likes'] ?? 0);
                        $bundle->dislikes_count = (int) ($first['dislikes'] ?? 0);
                        $bundle->uploaded_jalali = $first['created'] ?? $this->jalali->today();
                        $bundle->is_public = false;
                        $bundle->is_active = true;
                        $bundle->save();
                        $counts['bundles']++;
                    }

                    foreach ($rows as $idx => $itemRow) {
                        $fid = (string) $itemRow['file_id'];
                        if ($bundle->items()->where('telegram_file_id', $fid)->exists()) {
                            continue;
                        }
                        $bundle->items()->create([
                            'source' => 'telegram',
                            'type' => (string) ($itemRow['type'] ?? 'document'),
                            'telegram_file_id' => $fid,
                            'telegram_thumb_id' => $itemRow['thumb'] ?? null,
                            'file_size_bytes' => $this->parseHumanSize((string) ($itemRow['size'] ?? '')),
                            'sort_order' => $idx,
                        ]);
                        $counts['items']++;
                    }
                };

                $stmt = $pdo->query('SELECT * FROM files ORDER BY code ASC, id ASC');
                $currentCode = '';
                $currentRows = [];
                while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $code = (string) ($row['code'] ?? '');
                    if ($code === '' || empty($row['file_id'])) {
                        continue;
                    }
                    if ($currentCode !== '' && $code !== $currentCode) {
                        $flushBundleGroup($currentCode, $currentRows);
                        $currentRows = [];
                    }
                    $currentCode = $code;
                    $currentRows[] = $row;
                }
                if ($currentCode !== '' && $currentRows !== []) {
                    $flushBundleGroup($currentCode, $currentRows);
                }
            }

            if ($hasTable('file_downloads')) {
                $stmt = $pdo->query('SELECT * FROM file_downloads');
                while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $code = (string) ($row['code'] ?? '');
                    $tgId = (int) ($row['user_id'] ?? 0);
                    $bundleId = MediaBundle::query()->where('code', $code)->value('id');
                    $userId = $userMap[$tgId] ?? User::query()->where('telegram_id', $tgId)->value('id');
                    if (! $bundleId || ! $userId) {
                        continue;
                    }
                    $exists = MediaDownload::query()
                        ->where('bundle_id', $bundleId)
                        ->where('user_id', $userId)
                        ->exists();
                    if (! $exists) {
                        MediaDownload::query()->create([
                            'bundle_id' => $bundleId,
                            'user_id' => $userId,
                            'source' => 'telegram',
                            'created_at' => ! empty($row['first_at']) ? Carbon::createFromTimestamp((int) $row['first_at']) : now(),
                        ]);
                        $counts['downloads']++;
                    }
                }
            }

            if ($hasTable('ads')) {
                $stmt = $pdo->query('SELECT * FROM ads');
                while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $hasMedia = ! empty($row['chat']) && ! empty($row['msg']);
                    $kind = $hasMedia ? 'telegram_media' : 'text';
                    $chatId = $hasMedia ? (int) $row['chat'] : null;
                    $msgId = $hasMedia ? (int) $row['msg'] : null;
                    $pos = ($row['pos'] ?? 'back') === 'front' ? 'front' : 'back';
                    $adText = $row['text'] ?? null;

                    $exists = AdBanner::query()
                        ->where('kind', $kind)
                        ->where('position', $pos)
                        ->when($chatId !== null, fn ($q) => $q->where('telegram_chat_id', $chatId)->where('telegram_message_id', $msgId))
                        ->when($chatId === null, fn ($q) => $q->where('text', $adText))
                        ->exists();

                    if ($exists) {
                        continue;
                    }

                    AdBanner::query()->create([
                        'kind' => $kind,
                        'telegram_chat_id' => $chatId,
                        'telegram_message_id' => $msgId,
                        'text' => $adText,
                        'position' => $pos,
                        'is_active' => ($row['active'] ?? 'yes') === 'yes',
                    ]);
                    $counts['ads']++;
                }
            }

            if ($hasTable('tickets')) {
                $stmt = $pdo->query('SELECT * FROM tickets');
                while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $tgId = (int) ($row['user_id'] ?? 0);
                    $userId = $userMap[$tgId] ?? User::query()->where('telegram_id', $tgId)->value('id');
                    if (! $userId) {
                        continue;
                    }
                    $legacyTag = 'v2 #'.((int) ($row['id'] ?? 0) ?: (int) ($row['created'] ?? 0));
                    $subject = 'تیکت منتقل‌شده از '.$legacyTag;
                    if (Ticket::query()->where('user_id', $userId)->where('subject', $subject)->exists()) {
                        continue;
                    }
                    $ticket = Ticket::query()->create([
                        'user_id' => $userId,
                        'subject' => $subject,
                        'status' => in_array($row['status'] ?? 'open', ['open', 'answered', 'closed'], true) ? $row['status'] : 'open',
                        'channel' => 'telegram',
                    ]);
                    $ticket->messages()->create([
                        'sender_id' => $userId,
                        'sender_role' => 'user',
                        'body' => 'تیکت منتقل‌شده از v2 (بدون آرشیو متن در اسکیمای قدیمی)',
                    ]);
                    $counts['tickets']++;
                }
            }

            if ($hasTable('stats_day')) {
                $stmt = $pdo->query('SELECT * FROM stats_day');
                while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $j = (string) ($row['date'] ?? '');
                    if ($j === '') {
                        continue;
                    }
                    $gregDate = $this->jalali->jalaliToGregorianString($j) ?? now()->toDateString();
                    DailyStat::query()->updateOrCreate(
                        ['date_jalali' => $j],
                        [
                            'date_gregorian' => $gregDate,
                            'total_users' => (int) ($row['users'] ?? 0),
                            'new_users' => (int) ($row['new_users'] ?? 0),
                        ]
                    );
                    $counts['stats']++;
                }
            }

            if ($hasTable('settings')) {
                $s = $pdo->query('SELECT * FROM settings WHERE id = 1')?->fetch(PDO::FETCH_ASSOC);
                if (is_array($s)) {
                    $map = [
                        'status', 'start_text', 'caption', 'caption_mode', 'count_caption',
                        'lefts', 'left_active', 'getfile', 'off_text', 'join_text',
                        'media_channel', 'del_mode', 'del_time', 'like_active', 'shortlink',
                        'top_active', 'top_limit', 'contact_active', 'seen_active', 'seen_time',
                        'album', 'antispam', 'antispam_time', 'antispam_ban',
                        'inline_search', 'max_upload_mb', 'ad_active', 'ad_pos', 'blocked',
                    ];
                    $updates = [];
                    foreach ($map as $key) {
                        if (array_key_exists($key, $s) && $s[$key] !== null) {
                            $updates[$key] = (string) $s[$key];
                            $counts['settings']++;
                        }
                    }
                    if ($updates !== []) {
                        $this->settings->setMany($updates);
                    }

                    foreach (array_filter(explode('|', (string) ($s['channels'] ?? ''))) as $ch) {
                        LockChannel::query()->firstOrCreate(
                            ['bot_id' => null, 'channel_identifier' => $ch, 'kind' => is_numeric($ch) ? 'private' : 'public'],
                            ['is_active' => true]
                        );
                        $counts['locks']++;
                    }
                    foreach (array_filter(explode('|', (string) ($s['temp_channels'] ?? ''))) as $entry) {
                        $pos = strrpos($entry, ':');
                        if ($pos === false) {
                            continue;
                        }
                        $ch = substr($entry, 0, $pos);
                        $until = (int) substr($entry, $pos + 1);
                        if ($ch !== '' && $until > time()) {
                            LockChannel::query()->firstOrCreate(
                                ['bot_id' => null, 'channel_identifier' => $ch, 'kind' => 'temp'],
                                ['is_active' => true, 'expires_at' => Carbon::createFromTimestamp($until)]
                            );
                            $counts['locks']++;
                        }
                    }
                    if (! empty($s['seen_channel'])) {
                        LockChannel::query()->firstOrCreate(
                            ['bot_id' => null, 'channel_identifier' => (string) $s['seen_channel'], 'kind' => 'seen'],
                            ['is_active' => true]
                        );
                        $counts['locks']++;
                    }
                }
            }
        });

        return $counts;
    }

    /**
     * انتقال از جداول v1: haji (upload*) یا UPloder (dlfile).
     *
     * @return array{imported: int, skipped: int}
     */
    public function importLegacyMediaTable(PDO $pdo, string $source, string $table): array
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new \InvalidArgumentException('نام جدول نامعتبر است.');
        }

        $q = ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'pgsql' ? '"' : '`';
        $imported = 0;
        $skipped = 0;

        if ($source === 'haji') {
            $stmt = $pdo->query("SELECT {$q}hash{$q}, {$q}type{$q}, {$q}text{$q}, {$q}caption{$q} FROM {$q}{$table}{$q}");
            while ($stmt && ($r = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $code = (string) ($r['hash'] ?? '');
                $fid = (string) ($r['text'] ?? '');
                if ($code === '' || $fid === '') {
                    $skipped++;

                    continue;
                }
                $bundle = MediaBundle::query()->firstOrCreate(
                    ['code' => $code],
                    [
                        'caption' => ($r['caption'] ?? '') !== '' ? $r['caption'] : null,
                        'uploaded_jalali' => $this->jalali->today(),
                        'is_active' => true,
                    ]
                );
                if ($bundle->items()->where('telegram_file_id', $fid)->exists()) {
                    $skipped++;

                    continue;
                }
                $bundle->items()->create([
                    'source' => 'telegram',
                    'type' => (string) ($r['type'] ?? 'document'),
                    'telegram_file_id' => $fid,
                    'sort_order' => $bundle->items()->count(),
                ]);
                $imported++;
            }

            return ['imported' => $imported, 'skipped' => $skipped];
        }

        $stmt = $pdo->query(
            "SELECT {$q}code{$q}, {$q}file_id{$q}, {$q}type{$q}, {$q}file_size{$q}, {$q}caption{$q}, {$q}password{$q}, {$q}max_download{$q}, {$q}number_download{$q} FROM {$q}{$table}{$q}"
        );

        while ($stmt && ($r = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $code = (string) ($r['code'] ?? '');
            $fid = (string) ($r['file_id'] ?? '');
            if ($code === '' || $fid === '') {
                $skipped++;

                continue;
            }
            $rawPw = (string) ($r['password'] ?? '');
            $bundle = MediaBundle::query()->firstOrNew(['code' => $code]);
            if (! $bundle->exists) {
                $bundle->caption = ($r['caption'] ?? '') !== '' ? $r['caption'] : null;
                $bundle->password = $rawPw !== '' ? $this->hashLegacyPassword($rawPw) : null;
                $bundle->max_downloads = (int) ($r['max_download'] ?? 0);
                $bundle->downloads_count = (int) ($r['number_download'] ?? 0);
                $bundle->uploaded_jalali = $this->jalali->today();
                $bundle->is_active = true;
                $bundle->save();
            }
            if ($bundle->items()->where('telegram_file_id', $fid)->exists()) {
                $skipped++;

                continue;
            }
            $bundle->items()->create([
                'source' => 'telegram',
                'type' => (string) ($r['type'] ?? 'document'),
                'telegram_file_id' => $fid,
                'file_size_bytes' => $this->parseHumanSize((string) ($r['file_size'] ?? '')),
                'sort_order' => $bundle->items()->count(),
            ]);
            $imported++;
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    private function hashLegacyPassword(string $raw): string
    {
        if (str_starts_with($raw, '$2y$') || str_starts_with($raw, '$2b$') || str_starts_with($raw, '$argon')) {
            return $raw;
        }

        return Hash::make($raw);
    }

    private function parseHumanSize(string $size): int
    {
        $size = trim($size);
        if ($size === '') {
            return 0;
        }
        if (is_numeric($size)) {
            return (int) $size;
        }
        if (preg_match('/^([\d.]+)\s*(B|KB|K|MB|M|GB|G)$/i', $size, $m)) {
            $num = (float) $m[1];

            return match (strtoupper($m[2])) {
                'KB', 'K' => (int) round($num * 1024),
                'MB', 'M' => (int) round($num * 1024 * 1024),
                'GB', 'G' => (int) round($num * 1024 * 1024 * 1024),
                default => (int) round($num),
            };
        }

        return 0;
    }
}
