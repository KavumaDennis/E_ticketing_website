<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketCheckIn extends Model
{
    protected $fillable = [
        'ticket_id',
        'event_id',
        'user_id',
        'scanned_by_user_id',
        'scanned_by_role',
        'ticket_code',
        'note',
        'checked_in_at',
    ];

    protected $casts = [
        'checked_in_at' => 'datetime',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scanner()
    {
        return $this->belongsTo(User::class, 'scanned_by_user_id');
    }
}