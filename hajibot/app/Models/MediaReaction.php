<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaReaction extends Model
{
    protected $fillable = [
        'bundle_id',
        'user_id',
        'is_like',
    ];

    protected function casts(): array
    {
        return [
            'bundle_id' => 'integer',
            'user_id' => 'integer',
            'is_like' => 'boolean',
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
