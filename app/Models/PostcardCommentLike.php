<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostcardCommentLike extends Model
{
    protected $table = 'postcard_comment_likes';

    protected $fillable = [
        'postcard_comment_id',
        'user_id',
    ];

    public function comment()
    {
        return $this->belongsTo(PostcardComment::class, 'postcard_comment_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
