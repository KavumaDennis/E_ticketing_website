<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostcardComment extends Model
{
    protected $table = 'postcard_comments';

    protected $fillable = ['postcard_id', 'user_id', 'parent_id', 'comment'];

    public function postcard()
    {
        return $this->belongsTo(Postcard::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function parent()
    {
        return $this->belongsTo(PostcardComment::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(PostcardComment::class, 'parent_id')->latest();
    }

    public function likes()
    {
        return $this->hasMany(PostcardCommentLike::class, 'postcard_comment_id');
    }

    public function isLikedBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->likes()->where('user_id', $user->id)->exists();
    }
}
