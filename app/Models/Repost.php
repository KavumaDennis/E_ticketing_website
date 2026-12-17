<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Repost extends Model
{
    public const LIFETIME_HOURS = 24;

    protected $fillable = ['post_id', 'user_id', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];

    public function post()
    {
        return $this->belongsTo(Post::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive($query)
    {
        return $query->where('expires_at', '>', now());
    }
}
