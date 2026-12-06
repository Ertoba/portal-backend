<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CheckoutStockReservation extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'expires_at' => 'datetime',
        'next_check_at' => 'datetime',
        'cancel_requested_at' => 'datetime',
        'lease_expires_at' => 'datetime',
        'restored_at' => 'datetime',
        'attempts' => 'integer',
        'cart_snapshot' => 'array',
    ];
}
