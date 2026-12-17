<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageAttachment extends Model
{
    protected $fillable = ['message_id', 'path', 'type', 'size', 'name', 'duration_seconds', 'width', 'height', 'waveform'];

    protected function casts(): array
    {
        return [
            'waveform' => 'array',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function message()
    {
        return $this->belongsTo(Message::class);
    }
}
