<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemoryMedia extends Model
{
    protected $table = 'memory_media';

    protected $fillable = [
        'memory_id',
        'postcard_media_id',
        'path',
        'type',
        'order',
    ];

    protected $casts = [
        'order' => 'integer',
    ];

    public function memory()
    {
        return $this->belongsTo(Memory::class);
    }

    public function postcardMedia()
    {
        return $this->belongsTo(PostcardMedia::class);
    }
}
