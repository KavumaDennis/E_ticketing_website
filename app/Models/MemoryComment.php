<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemoryComment extends Model
{
    protected $fillable = [
        'memory_id',
        'user_id',
        'parent_id',
        'comment',
    ];

    public function memory()
    {
        return $this->belongsTo(Memory::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('created_at');
    }
}
