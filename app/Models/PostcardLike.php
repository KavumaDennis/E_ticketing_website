<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostcardLike extends Model
{
    protected $table = 'postcard_likes';

    protected $fillable = ['postcard_id', 'user_id'];

    public function postcard()
    {
        return $this->belongsTo(Postcard::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
