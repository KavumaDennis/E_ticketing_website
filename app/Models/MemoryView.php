<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemoryView extends Model
{
    protected $fillable = [
        'memory_id',
        'user_id',
        'viewed_at',
    ];

    protected $casts = [
        'viewed_at' => 'datetime',
    ];

    public function memory()
    {
        return $this->belongsTo(Memory::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
