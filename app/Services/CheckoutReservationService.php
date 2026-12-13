<?php

namespace App\Services;

use App\Models\CheckoutStockReservation;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Services\Order\OrderService;
use App\Support\Payment\KeepzAttemptState;
use App\Support\Payment\KeepzMoney;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * A short-lived SQL lease coordinates cancellation, not a long stock lock.
 * Provider I/O always happens after the claim transaction has committed.
 */
class CheckoutReservationService
{
    public function __construct(private readonly KeepzGatewayLifecycleService $gateway) {}

    public function register(Order $order, bool $newOrder = false, array $cartIds = [], bool $allowNonStock = false): ?CheckoutStockReservation
    {
        $webCart = $newOrder && $cartIds !== [];
        $nonStock = $allowNonStock && $order->module?->module_type === 'food';
        if (! (bool) config('checkout_reservations.enabled', true) || ! $this->available() || ! $this->eligible($order, $webCart || $nonStock)) {
            return null;
        }

        return DB::transaction(function () use ($order, $newOrder, $cartIds, $webCart, $nonStock) {
            $locked = $this->lockedOrder($order);
            if (! $locked || ! $this->eligible($locked, $webCart || $nonStock)) {
                return null;
            }
            $existing = CheckoutStockReservation::where('order_id', $locked->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing; // An intent/retry must never extend the deadline.
            }
            $snapshot = [];
            if ($newOrder && $cartIds && Schema::hasTable('carts')) {
                foreach (DB::table('carts')->whereIn('id', $cartIds)->orderBy('id')->get() as $row) {
                    $snapshot[] = ['id' => $row->id, 'hash' => $this->cartHash($row)];
                }
            }

            return CheckoutStockReservation::create([
                'order_id' => $locked->id,
                'source' => $newOrder ? 'new_order' : ($nonStock ? 'owner_intent_nonstock' : 'owner_intent'),
                'status' => 'reserved',
                'expires_at' => now()->addMinutes(max(1, (int) config('checkout_reservations.minutes', 15))),
                'cart_snapshot' => $snapshot ?: null,
            ]);
        }, 3);
    }

    public function allowsPaymentCreation(Order $order): bool
    {
        if (! in_array($order->payment_method, ['digital_payment', 'keepz', 'partial_payment'], true)
            || ! in_array($order->payment_status, ['unpaid', 'partially_paid'], true)
            || ! in_array($order->order_status, ['pending', 'failed'], true)
            || $order->canceled !== null
            || (float) $order->order_amount - (float) ($order->partially_paid_amount ?? 0) <= 0) {
            return false;
        }
        return ! $this->available()
            || ! CheckoutStockReservation::where('order_id', $order->id)->closedForPayment()->exists();
    }

    /** Called by a verified paid finalizer under its order-first transaction. */
    public function markPaid(Order $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            $locked = $this->lockedOrder($order);
            if (! $locked) {
                return false;
            }
            $reservation = $this->available()
                ? CheckoutStockReservation::where('order_id', $locked->id)->lockForUpdate()->first()
                : null;
            if (in_array($locked->order_status, ['canceled', 'cancelled'], true)
                || $locked->canceled !== null || $reservation?->restored_at !== null
                || $reservation?->status === 'released') {
                if ($reservation) {
                    $reservation->forceFill(['status' => 'needs_review', 'last_reason' => 'paid_after_release',
                        'lease_token' => null, 'lease_expires_at' => null])->saveOrFail();
                }
                Log::critical('Checkout payment requires manual reconciliation', [
                    'order_id' => $locked->id, 'reason' => 'paid_after_release',
                ]);

                return false;
            }
            $reservation?->forceFill(['status' => 'paid', 'lease_token' => null,
                'lease_expires_at' => null, 'next_check_at' => null, 'last_reason' => null])->saveOrFail();

            return true;
        }, 3);
    }

    public function clearPaidCart(Order $order): void
    {
        if (! $this->available() || ! Schema::hasTable('carts')) {
            return;
        }
        DB::transaction(function () use ($order): void {
            $locked = $this->lockedOrder($order);
            if (! $locked) {
                return;
            }
            $reservation = CheckoutStockReservation::where('order_id', $locked->id)->lockForUpdate()->first();
            if (! $reservation || $reservation->status !== 'paid' || ! $reservation->cart_snapshot) {
                return;
            }
            foreach ($reservation->cart_snapshot as $snapshot) {
                $row = DB::table('carts')->where('id', $snapshot['id'])->lockForUpdate()->first();
                if ($row && hash_equals((string) $snapshot['hash'], $this->cartHash($row))) {
                    DB::table('carts')->where('id', $row->id)->delete();
                }
            }
            $reservation->forceFill(['cart_snapshot' => null])->saveOrFail();
        }, 3);
    }

    public function requiresProviderCancellation(Order $order): bool
    {
        return $order->order_type !== 'parcel' && $order->payment_status !== 'paid'
            && in_array($order->payment_method, ['digital_payment', 'keepz', 'partial_payment'], true)
            && ($order->payment_method === 'keepz'
                || $this->payments($order)->where('payment_method', 'keepz')->exists()
                || ($this->available() && CheckoutStockReservation::where('order_id', $order->id)->exists()));
    }

    public function cancel(Order $order, array $data = [], bool $expiry = false): array
    {
        if (! $this->available()) {
            return $this->result($order, 'blocked', 'reservation_unavailable');
        }
        if (! $expiry) {
            if ($this->partialCancellationEligible($order)) {
                $this->registerPartialCancellation($order);
            } else {
                $this->register($order, false, [], true);
            }
        }

        $claim = DB::transaction(function () use ($order, $expiry): array {
            $locked = $this->lockedOrder($order);
            if (! $locked) {
                return ['result' => $this->result($order, 'blocked', 'order_missing')];
            }
            $reservation = CheckoutStockReservation::where('order_id', $locked->id)->lockForUpdate()->first();
            $existingPayments = $this->payments($locked)->orderBy('id')->lockForUpdate()->get();
            if ($existingPayments->contains(fn ($payment) => KeepzAttemptState::reviewRequired($payment)
                || ((bool) $payment->is_paid && $locked->payment_status !== 'paid'))) {
                return ['result' => $this->retainForReview($locked, $reservation)];
            }
            if ($this->hasPaidAttempt($locked) || $locked->payment_status === 'paid') {
                $this->markPaid($locked);

                return ['result' => $this->result($locked, 'paid', 'payment_confirmed')];
            }
            if (in_array($locked->order_status, ['canceled', 'cancelled'], true)) {
                return ['result' => $this->result($locked, 'canceled', 'already_canceled')];
            }
            if (! $reservation || ! $this->cancellationEligible($locked, $reservation) || $reservation->restored_at !== null) {
                return ['result' => $this->result($locked, 'blocked', 'order_not_cancellable')];
            }
            if ($expiry && (($reservation->expires_at->isFuture() && $reservation->cancel_requested_at === null)
                || $reservation->next_check_at?->isFuture())) {
                return ['result' => $this->result($locked, 'blocked', 'not_due')];
            }
            if ($reservation->status === 'paid') {
                return ['result' => $this->result($locked, 'paid', 'payment_confirmed')];
            }
            if ($reservation->status === 'reconciling' && $reservation->lease_expires_at?->isFuture()) {
                if (!$expiry && $reservation->cancel_requested_at === null) {
                    $reservation->forceFill(['cancel_requested_at' => now()])->saveOrFail();
                }
                return ['result' => $this->result($locked, 'unknown', 'reconciliation_busy')];
            }
            $token = (string) Str::uuid();
            $reservation->forceFill(['status' => 'reconciling', 'lease_token' => $token,
                'cancel_requested_at' => $reservation->cancel_requested_at ?? ($expiry ? null : now()),
                'lease_expires_at' => now()->addSeconds(max(180, (int) config('checkout_reservations.lease_seconds', 600))),
                'attempts' => $reservation->attempts + 1])->saveOrFail();
            $payments = $this->payments($locked)->orderBy('id')->get();

            return compact('locked', 'reservation', 'token', 'payments');
        }, 3);
        if (isset($claim['result'])) {
            return $claim['result'];
        }

        $reason = null;
        $verifiedIds = [];
        $unsentIds = [];
        $deadline = microtime(true) + max(30, (int) config('checkout_reservations.reconcile_seconds', 120));
        if ($claim['payments']->isEmpty() && $claim['reservation']->source !== 'new_order') {
            $reason = 'legacy_creation_evidence_missing';
        }
        if ($claim['payments']->count() > (int) config('checkout_reservations.max_attempts_per_order', 20)) {
            $reason = 'attempt_limit_requires_review';
        }
        foreach ($claim['payments'] as $payment) {
            if ($reason !== null) {
                break;
            }
            if (microtime(true) > $deadline) {
                $reason = 'verification_deadline';
                break;
            }
            if ((bool) $payment->is_paid) {
                $reason = 'payment_confirmed';
                break;
            }
            if ($payment->payment_method !== 'keepz') {
                $reason = 'foreign_gateway_attempt';
                break;
            }
            if (!KeepzAttemptState::allowProviderInspection($payment)) {
                $reason = 'provider_creation_inflight';
                break;
            }
            $metadata = json_decode($payment->additional_data ?? '[]', true);
            $metadata = is_array($metadata) ? $metadata : [];
            if (KeepzAttemptState::reviewRequired($payment)) {
                $reason = 'payment_requires_review';
                break;
            }
            // New protocol stores a durable row before starting provider I/O.
            // A prepared, never-started attempt can be revoked by closing the
            // order; creation guards use the same order lock on every entry.
            if (KeepzAttemptState::rejectedBeforeDispatch($payment)) {
                $verifiedIds[] = (string) $payment->id;
                $unsentIds[] = (string) $payment->id;
                continue;
            }
            if (! empty($metadata['keepz_intent_prepared_at'])
                && empty($metadata['keepz_creation_started_at'])
                && empty($metadata['keepz_order_url_received'])
                && empty($metadata['keepz_creation_unknown'])) {
                $verifiedIds[] = (string) $payment->id;

                continue;
            }
            try {
                $inspection = $this->gateway->inspect($payment);
                $state = $inspection['state'] ?? null;
                $providerStatus = strtolower(trim((string) ($inspection['provider_status'] ?? '')));
                if ($expiry && $claim['reservation']->cancel_requested_at === null
                    && $state === 'active' && $providerStatus !== 'initial') {
                    // The inventory deadline does not time out a payment already
                    // in flight. An unattended sweep may only cancel INITIAL.
                    $reason = 'payment_processing';
                    break;
                }
                // A customer-requested cancellation can also ask Keepz directly for a
                // receipt when a previously issued checkout URL disappears from status.
                if ($state === 'active' || ($state === 'absent'
                    && $claim['reservation']->cancel_requested_at !== null
                    && !empty($metadata['keepz_order_url_received'])
                    && empty($metadata['keepz_creation_unknown']))) {
                    $inspection = $this->gateway->cancel($payment);
                    $cancelState = $inspection['state'] ?? null;
                    // A successful DELETE must still be followed by status;
                    // network uncertainty and 6006 are never cancellation proof.
                    if ($cancelState !== 'paid' && ($state === 'active' || $cancelState === 'terminal')) {
                        $inspection = $this->gateway->inspect($payment->fresh() ?? $payment);
                    }
                }
                if (($inspection['state'] ?? '') === 'paid') {
                    $reason = 'payment_confirmed';
                    break;
                }
                $terminal = ($inspection['state'] ?? '') === 'terminal'
                    && in_array($inspection['provider_status'] ?? '', ['failed', 'failure', 'canceled', 'cancelled', 'expired'], true);
                // Not-found alone is deliberately not evidence of non-payment.
                // An in-flight provider create can become visible afterwards.
                if (! $terminal) {
                    $reason = 'payment_state_unverified';
                    break;
                }
                $verifiedIds[] = (string) $payment->id;
            } catch (Throwable) {
                $reason = 'provider_verification_unavailable';
                break;
            }
        }

        try {
            return DB::transaction(function () use ($order, $claim, $data, $reason, $verifiedIds, $unsentIds): array {
                $locked = $this->lockedOrder($order);
                if (! $locked) {
                    return $this->result($order, 'blocked', 'order_missing');
                }
                $reservation = CheckoutStockReservation::where('order_id', $locked->id)->lockForUpdate()->first();
                // Order lock serializes paid finalization, new intents and restore.
                $payments = $this->payments($locked)->orderBy('id')->lockForUpdate()->get();
                if ($payments->contains(fn ($payment) => KeepzAttemptState::reviewRequired($payment)
                    || ((bool) $payment->is_paid && $locked->payment_status !== 'paid'))) {
                    return $this->retainForReview($locked, $reservation);
                }
                if ($locked->payment_status === 'paid' || $payments->contains(fn ($p) => (bool) $p->is_paid)
                    || $reason === 'payment_confirmed') {
                    $this->markPaid($locked);

                    return $this->result($locked, 'paid', 'payment_confirmed');
                }
                if (! $reservation || ! hash_equals((string) $reservation->lease_token, $claim['token'])) {
                    return $this->result($locked, 'unknown', 'lease_changed');
                }
                if ($reservation->restored_at !== null) {
                    return $this->result($locked, 'blocked', 'stock_already_restored');
                }
                $currentIds = $payments->map(fn ($p) => (string) $p->id)->all();
                if ($reason === null && $currentIds !== $verifiedIds) {
                    $reason = 'payment_attempts_changed';
                }
                foreach ($payments as $payment) {
                    $metadata = json_decode($payment->additional_data ?? '{}', true);
                    if ($reason === null && (! empty($metadata['keepz_creation_inflight']) || KeepzAttemptState::reviewRequired($payment)
                        || (in_array((string) $payment->id, $unsentIds, true) && !KeepzAttemptState::rejectedBeforeDispatch($payment)))) {
                        $reason = 'payment_evidence_changed';
                        break;
                    }
                }
                if (! $this->cancellationEligible($locked, $reservation)) {
                    $reason = 'order_changed';
                }
                if ($reason !== null) {
                    $delay = min((int) config('checkout_reservations.max_retry_seconds', 3600),
                        max(30, (int) config('checkout_reservations.retry_seconds', 60)) * (2 ** min(6, max(0, $reservation->attempts - 1))));
                    $waitingForProcessing = $reason === 'payment_processing' && $reservation->cancel_requested_at === null;
                    $reservation->forceFill(['status' => $waitingForProcessing ? 'reserved' : 'needs_review', 'last_reason' => $reason,
                        'next_check_at' => now()->addSeconds($delay), 'lease_token' => null,
                        'lease_expires_at' => null])->saveOrFail();
                    // Normal payment processing is not an outage. Surface a
                    // long-running hold for operations without releasing stock.
                    if (! $waitingForProcessing || now()->gte($reservation->expires_at->copy()->addHour())) {
                        Log::critical('Checkout reservation retained pending reconciliation', [
                            'order_id' => $locked->id, 'reason' => $reason, 'attempts' => $reservation->attempts,
                        ]);
                    }

                    return $this->result($locked, 'unknown', $reason);
                }
                $partialRefund = $reservation->source === 'owner_partial_cancel';
                if ($partialRefund && (! Schema::hasTable('wallet_transactions') || $this->partialRefundLedger($locked)->exists())) {
                    throw new \RuntimeException('Partial refund requires manual ledger reconciliation.');
                }
                $canceled = app(OrderService::class)->cancel($locked, [
                    'reason' => $data['reason'] ?? 'Unpaid checkout reservation expired',
                    'note' => $data['note'] ?? null,
                    'actor' => $data['actor'] ?? 'customer',
                    'silent' => (bool) ($data['silent'] ?? false),
                ], providerVerified: true);
                if (! $canceled) {
                    throw new \RuntimeException('Cancellation did not acquire the one-time restore.');
                }
                if ($partialRefund) {
                    // The legacy refund helper can return true after swallowing
                    // a failed wallet credit. Never commit stock/order/admin
                    // changes unless the real order refund ledger proves it.
                    $refunds = $this->partialRefundLedger($locked)->get(['credit', 'debit']);
                    if ($refunds->count() !== 1
                        || ! KeepzMoney::same($refunds->first()->credit, $locked->partially_paid_amount)
                        || ! KeepzMoney::same($refunds->first()->debit, 0)) {
                        throw new \RuntimeException('Partial refund credit was not committed.');
                    }
                }
                $reservation->forceFill(['status' => 'released', 'restored_at' => now(), 'last_reason' => null,
                    'next_check_at' => null, 'lease_token' => null, 'lease_expires_at' => null])->saveOrFail();

                return $this->result($locked->fresh() ?? $locked, 'canceled', 'stock_released');
            }, 3);
        } catch (Throwable) {
            // Stock/catalog edits can invalidate an old variant. Roll back the
            // whole restore/refund, retain the reservation, and report safely.
            try {
                CheckoutStockReservation::where('order_id', $order->id)->where('lease_token', $claim['token'])->update([
                    'status' => 'needs_review', 'last_reason' => 'stock_restore_requires_review',
                    'next_check_at' => now()->addMinutes(5), 'lease_token' => null, 'lease_expires_at' => null,
                ]);
            } catch (Throwable) {
                // Leave the existing lease to expire if the database is down.
            }
            Log::critical('Checkout stock restoration requires manual reconciliation', [
                'order_id' => $order->id, 'reason' => 'stock_restore_requires_review',
            ]);

            return $this->result($order, 'unknown', 'stock_restore_requires_review');
        }
    }

    public function dueOrderIds(int $limit = 10): array
    {
        if (! (bool) config('checkout_reservations.enabled', true) || ! $this->available()) {
            return [];
        }

        return CheckoutStockReservation::whereIn('status', ['reserved', 'needs_review', 'reconciling'])
            ->whereNull('restored_at')
            ->where(fn ($q) => $q->where('expires_at', '<=', now())->orWhereNotNull('cancel_requested_at'))
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()))
            ->orderBy('expires_at')->limit(max(1, min(100, $limit)))->pluck('order_id')->all();
    }

    private function available(): bool
    {
        return Schema::hasTable('checkout_stock_reservations');
    }

    private function plainUnpaid(Order $order): bool
    {
        return in_array($order->payment_method, ['digital_payment', 'keepz'], true)
            && $order->payment_status === 'unpaid'
            && in_array($order->order_status, ['pending', 'failed'], true)
            && $order->canceled === null && $order->confirmed === null
            && $order->accepted === null && $order->processing === null && $order->delivered === null
            && ! (bool) $order->is_pos && (float) ($order->partially_paid_amount ?? 0) === 0.0;
    }

    private function eligible(Order $order, bool $webCart = false): bool
    {
        return $this->plainUnpaid($order) && $order->order_type !== 'parcel'
            && ($webCart || (bool) config('module.'.($order->module?->module_type ?? '').'.stock', false));
    }

    private function partialCancellationEligible(Order $order): bool
    {
        $total = KeepzMoney::minorUnits($order->order_amount);
        $partial = KeepzMoney::minorUnits($order->partially_paid_amount);

        return $order->payment_method === 'partial_payment' && $order->payment_status === 'partially_paid'
            && $total !== null && $partial !== null && $partial > 0 && $total > $partial
            && in_array($order->order_status, ['pending', 'failed'], true)
            && $order->order_type !== 'parcel' && ! (bool) $order->is_pos && ! (bool) $order->is_guest
            && (int) $order->user_id > 0 && $order->canceled === null && $order->confirmed === null
            && $order->accepted === null && $order->processing === null && $order->delivered === null;
    }

    /** Only an explicit owned cancellation enrolls partial-payment orders. */
    private function registerPartialCancellation(Order $order): void
    {
        if (! (bool) config('checkout_reservations.enabled', true)) {
            return;
        }
        DB::transaction(function () use ($order): void {
            $locked = $this->lockedOrder($order);
            if (! $locked || ! $this->partialCancellationEligible($locked)) {
                return;
            }
            $reservation = CheckoutStockReservation::where('order_id', $locked->id)->lockForUpdate()->first();
            if ($reservation) {
                if ($reservation->restored_at === null && $reservation->status !== 'paid') {
                    $reservation->forceFill(['source' => 'owner_partial_cancel', 'cancel_requested_at' => $reservation->cancel_requested_at ?? now()])->saveOrFail();
                }

                return;
            }
            CheckoutStockReservation::create([
                'order_id' => $locked->id, 'source' => 'owner_partial_cancel', 'status' => 'reserved',
                'expires_at' => now()->addMinutes(max(1, (int) config('checkout_reservations.minutes', 15))),
                'cancel_requested_at' => now(),
            ]);
        }, 3);
    }

    private function cancellationEligible(Order $order, CheckoutStockReservation $reservation): bool
    {
        return $reservation->source === 'owner_partial_cancel'
            ? $this->partialCancellationEligible($order)
            : $this->eligible($order, $reservation->cart_snapshot !== null || $reservation->source === 'owner_intent_nonstock');
    }

    private function partialRefundLedger(Order $order): \Illuminate\Database\Query\Builder
    {
        return DB::table('wallet_transactions')->where('user_id', $order->user_id)
            ->where('transaction_type', 'order_refund')->where('reference', (string) $order->id);
    }

    private function lockedOrder(Order $order): ?Order
    {
        return Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();
    }

    private function payments(Order $order): Builder
    {
        return PaymentRequest::query()->whereIn('attribute', ['order', 'order_place'])->where('attribute_id', $order->id);
    }

    private function hasPaidAttempt(Order $order): bool
    {
        return $this->payments($order)->where('is_paid', 1)->exists();
    }

    private function cartHash(object $row): string
    {
        $values = (array) $row;
        ksort($values);

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function result(Order $order, string $state, string $reason): array
    {
        return ['state' => $state, 'order_id' => $order->id, 'order_status' => $order->order_status,
            'payment_status' => $order->payment_status, 'reason' => $reason];
    }

    private function retainForReview(Order $order, ?CheckoutStockReservation $reservation): array
    {
        $reservation?->forceFill(['status' => 'needs_review', 'last_reason' => 'settlement_requires_review',
            'lease_token' => null, 'lease_expires_at' => null, 'next_check_at' => now()->addMinutes(5)])->saveOrFail();
        Log::critical('Checkout receipt requires manual reconciliation', ['order_id' => $order->id,
            'reason' => 'settlement_requires_review']);
        return $this->result($order, 'review', 'settlement_requires_review');
    }
}
