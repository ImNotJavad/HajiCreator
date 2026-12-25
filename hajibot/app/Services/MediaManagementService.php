<?php

namespace App\Services;

use App\Models\MediaBundle;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class MediaManagementService
{
    public function __construct(
        private readonly TelegramClient $tg,
        private readonly SettingService $settings,
        private readonly TextFormatter $formatter,
        private readonly JalaliDate $jalali,
    ) {}

    public function generateUniqueCode(?int $length = null): string
    {
        $len = max(4, $length ?? (int) config('hajibot.bot.code_length', 6));
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $maxIdx = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < $len; $i++) {
                $code .= $alphabet[random_int(0, $maxIdx)];
            }
            if (! MediaBundle::query()->where('code', $code)->exists()) {
                return $code;
            }
        }

        return bin2hex(random_bytes(4));
    }

    /**
     * ایجاد بسته رسانه از پنل وب (پشتیبانی از چند فایل هم‌زمان با پاک‌سازی فایل‌ها در صورت خطا).
     *
     * @param  UploadedFile[]  $uploadedFiles
     */
    public function createWebBundle(?User $uploader, array $attributes, array $uploadedFiles): MediaBundle
    {
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($uploader, $attributes, $uploadedFiles, &$storedPaths): MediaBundle {
                $code = trim((string) ($attributes['code'] ?? ''));
                if ($code === '') {
                    $code = $this->generateUniqueCode();
                }

                $rawPassword = trim((string) ($attributes['password'] ?? ''));

                $bundle = new MediaBundle([
                    'code' => $code,
                    'title' => ($attributes['title'] ?? null) !== '' ? trim((string) $attributes['title']) : null,
                    'caption' => ($attributes['caption'] ?? null) !== '' ? (string) $attributes['caption'] : null,
                    'password' => $rawPassword !== '' ? Hash::make($rawPassword) : null,
                    'max_downloads' => max(0, (int) ($attributes['max_downloads'] ?? 0)),
                    'is_public' => (bool) ($attributes['is_public'] ?? true),
                    'is_active' => (bool) ($attributes['is_active'] ?? true),
                    'category_id' => ! empty($attributes['category_id']) ? (int) $attributes['category_id'] : null,
                    'uploaded_jalali' => $this->jalali->today(),
                ]);
                $bundle->bot_id = ! empty($attributes['bot_id']) ? (int) $attributes['bot_id'] : null;
                $bundle->uploader_id = $uploader?->id;
                $bundle->save();

                $this->attachUploadedFiles($bundle, $uploadedFiles, $storedPaths);

                return $bundle->load('items');
            });
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                try {
                    Storage::disk('local')->delete($path);
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
    }

    /**
     * @param  UploadedFile[]  $uploadedFiles
     * @param  array<int, string>  $trackedPaths
     * @return array<int, string>
     */
    public function attachUploadedFiles(MediaBundle $bundle, array $uploadedFiles, array &$trackedPaths = []): array
    {
        $storedPaths = [];

        try {
            DB::transaction(function () use ($bundle, $uploadedFiles, &$storedPaths, &$trackedPaths): void {
                $nextOrder = (int) ($bundle->items()->max('sort_order') ?? -1) + 1;

                foreach ($uploadedFiles as $file) {
                    if (! $file instanceof UploadedFile || ! $file->isValid()) {
                        continue;
                    }
                    $mime = (string) ($file->getMimeType() ?? 'application/octet-stream');
                    $type = $this->detectTypeFromMime($mime);
                    $path = $file->store('bundles/'.$bundle->code, 'local');
                    if (is_string($path)) {
                        $storedPaths[] = $path;
                        $trackedPaths[] = $path;
                    }

                    $bundle->items()->create([
                        'source' => 'web',
                        'type' => $type,
                        'storage_disk' => 'local',
                        'storage_path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $mime,
                        'file_size_bytes' => (int) ($file->getSize() ?? 0),
                        'sort_order' => $nextOrder++,
                    ]);
                }
            });
        } catch (\Throwable $e) {
            // Mid-loop upload cleanup: remove any files written before failure (DB rows rolled back above)
            foreach ($storedPaths as $path) {
                try {
                    Storage::disk('local')->delete($path);
                } catch (\Throwable) {
                }
            }
            throw $e;
        }

        return $storedPaths;
    }

    public function setPassword(MediaBundle $bundle, ?string $plain): void
    {
        $bundle->password = ($plain !== null && $plain !== '') ? Hash::make($plain) : null;
        $bundle->save();
    }

    public function deleteItem(MediaItem $item): void
    {
        if ($item->storage_disk && $item->storage_path) {
            try {
                Storage::disk($item->storage_disk)->delete($item->storage_path);
            } catch (\Throwable) {
            }
        }
        $item->delete();
    }

    public function deleteBundle(MediaBundle $bundle): void
    {
        $bundle->loadMissing('items');
        foreach ($bundle->items as $item) {
            if ($item->storage_disk && $item->storage_path) {
                try {
                    Storage::disk($item->storage_disk)->delete($item->storage_path);
                } catch (\Throwable) {
                }
            }
        }
        $bundle->delete();
    }

    public function postToMediaChannel(MediaBundle $bundle): bool
    {
        $channel = (string) $this->settings->raw('media_channel', '');
        if ($channel === '') {
            return false;
        }
        $bundle->loadMissing('items');
        $items = $bundle->items;
        if ($items->isEmpty()) {
            return false;
        }

        $buttonText = (string) $this->settings->get('getfile', '📥 دریافت فایل');
        $link = $this->formatter->downloadLink($bundle->code, false);
        $keyboard = json_encode([
            'inline_keyboard' => [[['text' => $buttonText, 'url' => $link]]],
        ], JSON_UNESCAPED_UNICODE) ?: null;
        $caption = $this->buildChannelPostCaption($bundle, $items->count(), $link);

        $count = $items->count();
        $albumable = ['photo', 'video', 'audio', 'document'];
        $allHaveTgId = $items->every(fn (MediaItem $i) => ! empty($i->telegram_file_id));
        $allAlbumable = $items->every(fn (MediaItem $i) => in_array($i->type, $albumable, true));

        if ($allHaveTgId && $count > 1 && $count <= 10 && $allAlbumable) {
            $media = [];
            foreach ($items->values() as $idx => $item) {
                $entry = ['type' => $item->type, 'media' => $item->telegram_file_id];
                if ($idx === 0 && $caption !== '') {
                    $entry['caption'] = $caption;
                    $entry['parse_mode'] = 'HTML';
                }
                $media[] = $entry;
            }
            $res = $this->tg->sendMediaGroup($media, $channel);

            return (bool) ($res && ! empty($res['ok']));
        }

        $okAny = false;
        foreach ($items->values() as $idx => $item) {
            $isLast = ($idx === $count - 1);
            $cap = $isLast ? $caption : '';

            if (! empty($item->telegram_file_id)) {
                $params = [
                    'chat_id' => $channel,
                    $item->type => $item->telegram_file_id,
                    'reply_markup' => $isLast ? $keyboard : null,
                ];
                if ($cap !== '' && ! in_array($item->type, ['sticker', 'video_note'], true)) {
                    $params['caption'] = $cap;
                    $params['parse_mode'] = 'HTML';
                }
                if (in_array($item->type, ['document', 'video'], true) && ! empty($item->telegram_thumb_id)) {
                    $params['thumbnail'] = $item->telegram_thumb_id;
                }
                $res = $this->tg->sendMedia($item->type, $params);
            } elseif ($item->storage_disk && $item->storage_path && Storage::disk($item->storage_disk)->exists($item->storage_path)) {
                $fullPath = Storage::disk($item->storage_disk)->path($item->storage_path);
                $methodMap = ['photo' => 'sendPhoto', 'video' => 'sendVideo', 'audio' => 'sendAudio', 'animation' => 'sendAnimation'];
                $method = $methodMap[$item->type] ?? 'sendDocument';
                $field = match ($method) {
                    'sendPhoto' => 'photo',
                    'sendVideo' => 'video',
                    'sendAudio' => 'audio',
                    'sendAnimation' => 'animation',
                    default => 'document',
                };
                $params = [
                    'chat_id' => $channel,
                    'reply_markup' => $isLast ? $keyboard : null,
                ];
                if ($cap !== '') {
                    $params['caption'] = $cap;
                    $params['parse_mode'] = 'HTML';
                }
                $res = $this->tg->sendMultipart($method, $params, $field, $fullPath, $item->original_name);
                $extractedId = TelegramClient::extractUploadedFileId($res, $field);
                if ($extractedId) {
                    $item->telegram_file_id = $extractedId;
                    $item->save();
                }
            } else {
                continue;
            }

            if ($res && ! empty($res['ok'])) {
                $okAny = true;
            }
        }

        return $okAny;
    }

    public function csvExport(): string
    {
        $rows = MediaBundle::query()
            ->whereNull('bot_id')
            ->withCount('items')
            ->orderByDesc('downloads_count')
            ->get();

        $out = "code,title,files,downloads,likes,created\n";
        foreach ($rows as $b) {
            $out .= TextFormatter::escapeCsvCell($b->code).','
                .TextFormatter::escapeCsvCell((string) ($b->title ?? '')).','
                .(int) $b->items_count.','
                .(int) $b->downloads_count.','
                .(int) $b->likes_count.','
                .TextFormatter::escapeCsvCell((string) ($b->uploaded_jalali ?? ''))."\n";
        }

        return $out;
    }

    private function buildChannelPostCaption(MediaBundle $bundle, int $count, string $link): string
    {
        $cap = trim((string) ($bundle->caption ?? ''));
        $safeCap = TelegramClient::escapeHtml($cap);
        $safeLink = TelegramClient::escapeHtml($link);
        $text = $safeCap !== '' ? "{$safeCap}\n\n🔗 {$safeLink}" : "🎬 رسانهٔ جدید منتشر شد!\n\n🔗 {$safeLink}";
        if ($count > 1) {
            $text .= "\n\n📦 تعداد فایل‌های این بسته: {$count}";
        }
        $footer = trim((string) $this->settings->raw('channel_post_footer', ''));
        if ($footer !== '') {
            $text .= "\n\n".TelegramClient::escapeHtml($footer);
        }

        return TelegramClient::truncateHtmlSafe($text, 1020);
    }

    private function detectTypeFromMime(string $mime): string
    {
        if ($mime === 'image/gif') {
            return 'animation';
        }
        if (str_starts_with($mime, 'image/')) {
            return 'photo';
        }
        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }
        if (str_starts_with($mime, 'audio/')) {
            return 'audio';
        }

        return 'document';
    }
}
