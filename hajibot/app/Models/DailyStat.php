<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyStat extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'date_jalali';

    protected $keyType = 'string';

    protected $fillable = [
        'date_jalali',
        'date_gregorian',
        'total_users',
        'new_users',
        'total_downloads',
        'unique_downloads',
    ];

    protected function casts(): array
    {
        return [
            'date_gregorian' => 'date',
            'total_users' => 'integer',
            'new_users' => 'integer',
            'total_downloads' => 'integer',
            'unique_downloads' => 'integer',
        ];
    }
}
