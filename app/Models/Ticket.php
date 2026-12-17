<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $fillable = [
        'ticket_purchase_id',
        'event_id',
        'ticket_code',
        'ticket_type',
        'quantity',
        'qr_code_path',
    ];

    // Each ticket belongs to a purchase
    public function purchase()
    {
        return $this->belongsTo(TicketPurchase::class, 'ticket_purchase_id');
    }

    // Each ticket belongs to an event
    public function event()
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    // A ticket can have many transfer attempts
    public function transfers()
    {
        return $this->hasMany(TicketTransfer::class);
    }

    public function isPendingTransfer()
    {
        return $this->transfers()->where('status', 'pending')->exists();
    }

    public function latestAcceptedTransfer()
    {
        return $this->hasOne(TicketTransfer::class)->where('status', 'accepted')->latestOfMany();
    }

    public function checkIns()
    {
        return $this->hasMany(TicketCheckIn::class);
    }

    public function checkIn()
    {
        return $this->hasOne(TicketCheckIn::class);
    }

    /**
     * The current holder. A completed transfer reparents the ticket onto the
     * recipient's purchase, so this follows the ticket rather than the original buyer.
     */
    public function holder(): ?User
    {
        $purchase = $this->purchase;

        if (! $purchase || $purchase->user_id === null) {
            return null;
        }

        return User::find($purchase->user_id);
    }

    public function isCheckedIn(): bool
    {
        return $this->checkIns()->exists();
    }
}
