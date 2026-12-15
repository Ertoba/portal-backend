<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class KeepzSavedCard extends Model
{
    use HasUuids;

    protected $fillable = [
        'customer_id', 'gateway_scope', 'token_hash', 'token', 'last_four', 'brand',
        'expires_at', 'revoked_at',
    ];

    protected $hidden = ['token', 'token_hash', 'gateway_scope'];

    protected $casts = [
        'token' => 'encrypted',
        'expires_at' => 'date',
        'revoked_at' => 'datetime',
    ];
}
