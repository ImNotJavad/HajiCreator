<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaItem extends Model
{
    protected $fillable = [
        'bundle_id',
        'source',
        'type',
        'telegram_file_id',
        'telegram_thumb_id',
        'storage_disk',
        'storage_path',
        'original_name',
        'mime_type',
        'file_size_bytes',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'bundle_id' => 'integer',
            'file_size_bytes' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(MediaBundle::class, 'bundle_id');
    }

    public function humanSize(): string
    {
        $bytes = (int) $this->file_size_bytes;
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log($bytes, 1024));
        $i = min($i, count($units) - 1);

        return round($bytes / (1024 ** $i), 2).' '.$units[$i];
    }

    public function typeFa(): string
    {
        return match ($this->type) {
            'document' => 'فایل',
            'video' => 'ویدیو',
            'photo' => 'عکس',
            'voice' => 'ویس',
            'audio' => 'موزیک',
            'animation' => 'گیف',
            'sticker' => 'استیکر',
            'video_note' => 'ویدیو یادداشت',
            default => $this->type,
        };
    }

    public function isWebDownloadable(): bool
    {
        if ($this->source === 'web' && $this->storage_path) {
            return (bool) config('hajibot.site.allow_web_direct_download', true);
        }
        if ($this->telegram_file_id && config('hajibot.site.allow_telegram_proxy_download', true)) {
            $maxBytes = (int) config('hajibot.site.telegram_max_getfile_mb', 20) * 1024 * 1024;

            return $this->file_size_bytes <= 0 || $this->file_size_bytes <= $maxBytes;
        }

        return false;
    }
}
