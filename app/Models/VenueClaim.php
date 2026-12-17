<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VenueClaim extends Model
{
    protected $fillable = [
        'place_id',
        'user_id',
        'business_name',
        'contact_email',
        'evidence',
        'status',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public function place()
    {
        return $this->belongsTo(Place::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
