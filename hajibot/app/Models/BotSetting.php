<?php

namespace App\Models;

use App\Services\RustEngineClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class BotSetting extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'value',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $flush = static function (): void {
            Cache::forget('hajibot.settings.all');
            app(RustEngineClient::class)->invalidateAfterCommit('master');
        };
        static::saved($flush);
        static::deleted($flush);
    }
}
