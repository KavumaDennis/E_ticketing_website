<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostcardRepost extends Model
{
    public const LIFETIME_HOURS = 24;

    protected $table = 'postcard_reposts';

    protected $fillable = ['postcard_id', 'user_id', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];

    public function postcard()
    {
        return $this->belongsTo(Postcard::class);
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
