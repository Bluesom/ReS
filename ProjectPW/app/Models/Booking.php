<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    protected $fillable = [
        'source_id', 'guest_profile_id', 'room_type_id', 'room_id',
        'check_in', 'check_out', 'guests', 'status', 'total_amount',
        'base_amount', 'applied_offer', 'offer_discount_amount', 'requests',
        'payment_status', 'payment_method', 'paid_at',
        'currency', 'tax_rate', 'tax_amount', 'deposit_amount',
        'payment_due_at', 'invoice_number',
        'idempotency_key', 'idempotency_hash',
    ];

    protected $casts = [
        'check_in' => 'date:Y-m-d',
        'check_out' => 'date:Y-m-d',
        'guests' => 'integer',
        'total_amount' => 'float',
        'base_amount' => 'float',
        'offer_discount_amount' => 'float',
        'applied_offer' => 'array',
        'paid_at' => 'datetime',
        'tax_rate' => 'float',
        'tax_amount' => 'float',
        'deposit_amount' => 'float',
        'payment_due_at' => 'datetime',
    ];

    public function guestProfile(): BelongsTo
    {
        return $this->belongsTo(GuestProfile::class);
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }
}
