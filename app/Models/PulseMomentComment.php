<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PulseMomentComment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'moment_id',
        'user_id',
        'body',
        'moderation_status',
    ];

    public function moment()
    {
        return $this->belongsTo(PulseMoment::class, 'moment_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
