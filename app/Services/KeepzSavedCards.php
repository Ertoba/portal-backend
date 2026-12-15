<?php

namespace App\Services;

use App\Models\KeepzSavedCard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class KeepzSavedCards
{
    public function active(int $customer, string $scope): Builder
    {
        return KeepzSavedCard::query()->where('customer_id', $customer)
            ->where('gateway_scope', $scope)->whereNull('revoked_at')->whereNotNull('token')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()));
    }

    public function remember(int $customer, string $scope, array $response, CarbonImmutable $consentedAt): void
    {
        $token = $response['token'] ?? null;
        $mask = $response['cardMask'] ?? null;
        if (!is_string($token) || !Str::isUuid($token, 4) || !is_string($mask)
            || !preg_match('/\A(?:\d{0,6})\*{4,15}(\d{4})\z/', str_replace(' ', '', $mask), $digits)) {
            return;
        }
        $expiry = $response['expirationDate'] ?? null;
        $brand = $response['cardBrand'] ?? null;
        $attributes = [
            'token' => $token,
            'last_four' => $digits[1],
            'brand' => is_string($brand) && preg_match('/\A[A-Za-z0-9 -]{1,24}\z/', $brand) ? $brand : null,
            'expires_at' => is_string($expiry) && preg_match('/\A(0[1-9]|1[0-2])\/(\d{2})\z/', $expiry, $parts)
                ? CarbonImmutable::create(2000 + (int) $parts[2], (int) $parts[1], 1)->endOfMonth() : null,
        ];
        DB::transaction(function () use ($customer, $scope, $token, $attributes, $consentedAt): void {
            // Serialize imports and account closure on the owning row. A late
            // provider callback cannot undo a removal after this consent.
            if (!DB::table('users')->where('id', $customer)->lockForUpdate()->first(['id'])) {
                return;
            }
            $card = KeepzSavedCard::query()->firstOrNew([
                'customer_id' => $customer, 'gateway_scope' => $scope,
                'token_hash' => hash('sha256', strtolower($token)),
            ]);
            if ($card->revoked_at && !$card->revoked_at->lt($consentedAt)) {
                return;
            }
            $card->fill($attributes + ['revoked_at' => null])->saveOrFail();
        }, 1);
    }

    public function forget(int $customer, string $cardId): void
    {
        DB::transaction(function () use ($customer, $cardId): void {
            DB::table('users')->where('id', $customer)->lockForUpdate()->first(['id']);
            KeepzSavedCard::query()->where('customer_id', $customer)->whereKey($cardId)
                ->whereNull('revoked_at')->update(['token' => null, 'revoked_at' => now()]);
        }, 1);
    }
}
