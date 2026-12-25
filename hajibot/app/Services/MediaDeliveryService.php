<?php

namespace App\Services;

use App\Models\MediaBundle;
use App\Models\MediaDownload;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Handles web media password verification, atomic download tracking, reactions, and secure file streaming.
 * (Telegram media delivery is handled natively by the Rust HajiEngine.)
 */
class MediaDeliveryService
{
    private const ALLOWED_STORAGE_DISKS = ['local', 'private', 'public'];

    public function __construct(
        private readonly TelegramClient $tg,
    ) {}

    public function verifyPassword(MediaBundle $bundle, string $input): bool
    {
        if (! $bundle->hasPassword()) {
            return true;
        }

        $stored = (string) $bundle->password;
        if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2b$') || str_starts_with($stored, '$argon')) {
            return Hash::check($input, $stored);
        }

        // ارتقای خودکار پسوردهای plaintext لگاسی هنگام اولین ورود صحیح
        if (hash_equals($stored, $input)) {
            $bundle->password = Hash::make($input);
            $bundle->save();

            return true;
        }

        return false;
    }

    public function recordDownloadAtomic(MediaBundle $bundle, ?User $user, ?string $ipHash = null, string $source = 'web'): bool
    {
        return DB::transaction(function () use ($bundle, $user, $ipHash, $source): bool {
            $updated = DB::table('media_bundles')
                ->where('id', $bundle->id)
                ->where(function ($q): void {
                    $q->where('max_downloads', 0)
                        ->orWhereColumn('downloads_count', '<', 'max_downloads');
                })
                ->increment('downloads_count');

            if ($updated === 0) {
                return false;
            }

            if ($user !== null) {
                // PostgreSQL-safe conflict handling inside DB::transaction (never triggers 25P02!)
                DB::table('media_downloads')->insertOrIgnore([
                    'bundle_id' => $bundle->id,
                    'user_id' => $user->id,
                    'ip_hash' => $ipHash,
                    'source' => $source,
                    'created_at' => now(),
                ]);
            } elseif ($ipHash !== null) {
                $exists = MediaDownload::query()
                    ->where('bundle_id', $bundle->id)
                    ->whereNull('user_id')
                    ->where('ip_hash', $ipHash)
                    ->exists();
                if (! $exists) {
                    MediaDownload::query()->create([
                        'bundle_id' => $bundle->id,
                        'user_id' => null,
                        'ip_hash' => $ipHash,
                        'source' => $source,
                        'created_at' => now(),
                    ]);
                }
            }

            $bundle->refresh();

            return true;
        });
    }

    /**
     * واکنش لایک/دیسلایک (تکرار ممنوع برای هر کاربر در وب و تلگرام).
     *
     * @return string|array{likes: int, dislikes: int}
     */
    public function react(MediaBundle $bundle, User $user, bool $isLike): string|array
    {
        return DB::transaction(function () use ($bundle, $user, $isLike): string|array {
            $now = now();
            // PostgreSQL-safe conflict handling inside DB::transaction (never triggers 25P02!)
            $inserted = DB::table('media_reactions')->insertOrIgnore([
                'bundle_id' => $bundle->id,
                'user_id' => $user->id,
                'is_like' => $isLike,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 0) {
                return 'duplicate';
            }

            if ($isLike) {
                $bundle->increment('likes_count');
            } else {
                $bundle->increment('dislikes_count');
            }
            $bundle->refresh();

            return [
                'likes' => (int) $bundle->likes_count,
                'dislikes' => (int) $bundle->dislikes_count,
            ];
        });
    }

    public function streamItemForWeb(MediaBundle $bundle, MediaItem $item, ?User $user, string $ipAddress): Response
    {
        abort_if(! $bundle->is_active || (int) $item->bundle_id !== (int) $bundle->id, 404);
        abort_if($bundle->isLimitReached(), 403, 'محدودیت دانلود این فایل به پایان رسیده است.');

        $ipHash = hash('sha256', $ipAddress.'|'.config('app.key'));

        if ($item->source === 'web' && $item->storage_disk && $item->storage_path) {
            // Strict disk allowlist + cross-platform path traversal guard (rejects .., /, \)
            abort_unless(in_array($item->storage_disk, self::ALLOWED_STORAGE_DISKS, true), 404);
            abort_if(
                str_contains($item->storage_path, '..')
                || str_contains($item->storage_path, '\\')
                || str_starts_with($item->storage_path, '/'),
                404
            );
            abort_unless(Storage::disk($item->storage_disk)->exists($item->storage_path), 404);
            abort_unless($this->recordDownloadAtomic($bundle, $user, $ipHash, 'web'), 403, 'سقف دانلود تکمیل شده است.');

            $filename = $item->original_name ?: ($bundle->code.'-'.$item->id);

            return Storage::disk($item->storage_disk)->download(
                $item->storage_path,
                $filename,
                ['X-Content-Type-Options' => 'nosniff']
            );
        }

        if ($item->telegram_file_id && $item->isWebDownloadable()) {
            $fileInfo = $this->tg->getFile($item->telegram_file_id);
            $filePath = $fileInfo['file_path'] ?? null;
            abort_if(! $filePath, 502, 'امکان دریافت فایل از تلگرام وجود ندارد.');

            $resp = $this->tg->downloadFile($filePath);
            abort_if(! $resp || ! $resp->ok(), 502, 'دریافت فایل از سرور تلگرام ناموفق بود.');
            abort_unless($this->recordDownloadAtomic($bundle, $user, $ipHash, 'web'), 403, 'سقف دانلود تکمیل شده است.');

            $filename = $item->original_name ?: basename($filePath);
            $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?: ($bundle->code.'-'.$item->id);
            $disposition = HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                str_replace(['/', '\\', "\r", "\n"], '_', $filename),
                str_replace(['/', '\\', "\r", "\n"], '_', $asciiFallback)
            );

            $bodyStream = $resp->toPsrResponse()->getBody();

            return response()->stream(function () use ($bodyStream): void {
                while (! $bodyStream->eof()) {
                    echo $bodyStream->read(65536);
                }
            }, 200, [
                'Content-Type' => $item->mime_type ?: ($resp->header('Content-Type') ?: 'application/octet-stream'),
                'Content-Disposition' => $disposition,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort(403, 'این فایل فقط از طریق ربات تلگرام قابل دریافت است.');
    }
}
