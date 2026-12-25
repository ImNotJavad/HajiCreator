<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaDownload extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'bundle_id',
        'user_id',
        'ip_hash',
        'source',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'bundle_id' => 'integer',
            'user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(MediaBundle::class, 'bundle_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
