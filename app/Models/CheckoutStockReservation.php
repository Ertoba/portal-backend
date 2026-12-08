<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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

    public function scopeClosedForPayment(Builder $query): Builder
    {
        return $query->where(function (Builder $reservation): void {
            $reservation->where('status', '!=', 'reserved')
                ->orWhereNotNull('restored_at')
                ->orWhereNotNull('cancel_requested_at')
                ->orWhere('expires_at', '<=', now());
        });
    }
}
