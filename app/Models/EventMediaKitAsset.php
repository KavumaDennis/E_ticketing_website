<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventMediaKitAsset extends Model
{
    protected $fillable = [
        'event_id',
        'uploaded_by_user_id',
        'title',
        'asset_type',
        'file_path',
        'mime_type',
        'file_size',
        'downloads_count',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'downloads_count' => 'integer',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function getUrlAttribute(): string
    {
        return asset('storage/'.ltrim($this->file_path, '/'));
    }
}
