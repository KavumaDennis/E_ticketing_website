<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VibePresencePing extends Model
{
    protected $fillable = [
        'session_hash',
        'geohash_cell',
        'cell_lat',
        'cell_lng',
        'city',
        'expires_at',
    ];

    protected $casts = [
        'cell_lat' => 'float',
        'cell_lng' => 'float',
        'expires_at' => 'datetime',
    ];
}
