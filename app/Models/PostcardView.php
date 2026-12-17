<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostcardView extends Model
{
    protected $table = 'postcard_views';

    protected $fillable = ['postcard_id', 'user_id', 'viewed_at'];

    protected $casts = ['viewed_at' => 'datetime'];

    public function postcard()
    {
        return $this->belongsTo(Postcard::class);
    }

    public function viewer()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
