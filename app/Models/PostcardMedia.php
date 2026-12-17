<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostcardMedia extends Model
{
    protected $table = 'postcard_media';

    protected $fillable = ['postcard_id', 'path', 'type', 'order'];

    public function postcard()
    {
        return $this->belongsTo(Postcard::class);
    }
}
