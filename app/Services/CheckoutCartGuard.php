<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Prevent a retained, unpaid cart from becoming a second order under a new key.
 *
 * Called before account creation/cart claims and before any placement effects.
 * The caller must hold this transaction through reservation registration. These
 * are current/locking reads: an earlier repeatable-read snapshot must not hide
 * the reservation committed by a checkout which held these same cart rows.
 */
final class CheckoutCartGuard
{
    public function lockAndCheck(Request $request, bool $prescription = false): ?JsonResponse
    {
        // Buy-now is an inline purchase, not the stored cart. Its payload's `id`
        // is not proof of a persisted cart ID, even when the numbers coincide.
        if ($prescription || $request->input('order_type') === 'parcel'
            || (int) $request->input('is_buy_now', 0) === 1
            || !Schema::hasTable('checkout_stock_reservations') || !Schema::hasTable('carts')) {
            return null;
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Checkout cart locks require the placement transaction.');
        }

        $user = $request->input('user');
        $userId = $user?->id ?? $request->input('guest_id');
        $isGuest = $user ? 0 : 1;
        $moduleId = getModuleId($request->header('moduleId'));
        $storeId = $request->input('store_id');
        if (!$userId || !$moduleId || !$storeId) {
            return null; // Existing placement validation owns malformed requests.
        }

        $cartIds = DB::table('carts')->where('user_id', $userId)->where('is_guest', $isGuest)
            ->where('module_id', $moduleId)->where('store_id', $storeId)
            ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (string) $id)->all();
        if ($cartIds === []) {
            return null;
        }

        // Scope by store/module, but not the order's original owner: logging in
        // or creating an account legitimately reparents the very same cart IDs.
        // Never return an order ID here; ownership proof/recovery is separate.
        $reservations = DB::table('checkout_stock_reservations as reservation')
            ->join('orders', 'orders.id', '=', 'reservation.order_id')
            ->where('orders.module_id', $moduleId)->where('orders.store_id', $storeId)
            ->whereIn('reservation.status', ['reserved', 'reconciling', 'needs_review'])
            ->whereNull('reservation.restored_at')->whereNotNull('reservation.cart_snapshot')
            ->orderBy('reservation.id')->sharedLock()->get(['reservation.cart_snapshot']);

        foreach ($reservations as $reservation) {
            $snapshot = json_decode($reservation->cart_snapshot, true);
            foreach (is_array($snapshot) ? $snapshot : [] as $line) {
                if (is_array($line) && isset($line['id'])
                    && in_array((string) $line['id'], $cartIds, true)) {
                    return response()->json(['errors' => [[
                        'code' => 'checkout_cart_reserved',
                        'message' => 'This cart has an unpaid checkout. Resume or cancel that checkout before placing it again.',
                    ]]], 409);
                }
            }
        }

        return null;
    }
}
