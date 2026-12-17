<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostMedia extends Model
{
    protected $table = 'post_media';

    protected $fillable = ['post_id', 'path', 'type', 'order'];

    public function post()
    {
        return $this->belongsTo(Post::class);
    }
}
