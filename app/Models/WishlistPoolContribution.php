<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WishlistPoolContribution extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'pool_id',
        'contributor_user_id',
        'guest_name',
        'guest_email',
        'amount',
        'tokens_used',
        'bonus_tokens_awarded',
        'message',
        'is_anonymous',
        'payment_reference',
        'flw_ref',
        'status',
        'paid_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'tokens_used' => 'integer',
        'bonus_tokens_awarded' => 'integer',
        'is_anonymous' => 'boolean',
        'paid_at' => 'datetime',
    ];

    public function pool()
    {
        return $this->belongsTo(WishlistGiftPool::class, 'pool_id');
    }

    public function contributor()
    {
        return $this->belongsTo(User::class, 'contributor_user_id');
    }
}
