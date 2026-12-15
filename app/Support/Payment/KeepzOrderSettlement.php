<?php

namespace App\Support\Payment;

use App\Jobs\ImportKeepzSavedCard;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Services\CheckoutReservationService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** The callback and status-recovery paths share one order-first transition. */
final class KeepzOrderSettlement
{
    public function __construct(private readonly CheckoutReservationService $reservations) {}

    public static function handles(PaymentRequest $payment): bool
    {
        return in_array($payment->attribute, ['order', 'order_place'], true) && (int) $payment->attribute_id > 0;
    }

    public function settle(PaymentRequest $payment, array $payload, ?Closure $fulfill = null): void
    {
        if (!self::handles($payment) || !KeepzStatusIdentity::matches((string) $payment->id, $payload)
            || strtolower(trim((string) ($payload['status'] ?? $payload['orderStatus'] ?? ''))) !== 'success') {
            return;
        }
        DB::transaction(function () use ($payment, $payload, $fulfill): void {
            $order = Order::withoutGlobalScopes()->whereKey($payment->attribute_id)->lockForUpdate()->first();
            $locked = PaymentRequest::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (!$locked || (bool) $locked->is_paid) {
                return;
            }
            $amount = $payload['amount'] ?? $payload['acquiringAmount'] ?? null;
            $currency = $payload['initialCurrency'] ?? $payload['currency'] ?? null;
            if (($amount !== null && !KeepzMoney::same($amount, $locked->payment_amount))
                || ($currency !== null && strtoupper((string) $currency) !== strtoupper((string) $locked->currency_code))) {
                Log::critical('Keepz order receipt needs review', ['order_id' => (int) $locked->attribute_id, 'payment_id' => (string) $locked->id, 'reason' => 'verified_response_mismatch']);
                return;
            }
            $metadata = json_decode($locked->additional_data ?: '{}', true);
            $metadata = is_array($metadata) ? $metadata : [];
            $metadata['keepz_paid_at'] = now()->toIso8601String();
            $metadata['keepz_verified_success'] = true;
            $locked->is_paid = 1;
            $locked->payment_method = 'keepz';
            $locked->transaction_id = (string) ($payload['transactionId'] ?? $payload['orderId'] ?? $locked->id);

            $reviewReason = !$order ? 'order_missing' : null;
            if ($order && $order->payment_status === 'paid') {
                $reviewReason = 'another_attempt_already_settled';
            }
            if ($order && !KeepzMoney::same(round((float) $order->order_amount - (float) $order->partially_paid_amount, 2), $locked->payment_amount)) {
                $reviewReason = 'order_amount_changed';
            }
            if ($order && !$reviewReason && !$this->reservations->markPaid($order)) {
                $reviewReason = 'reservation_already_released';
            }
            if ($reviewReason) {
                // Preserve the real money receipt, never revive a canceled
                // order or consume another customer's released inventory.
                $metadata['keepz_settlement_review_required'] = $reviewReason;
                Log::critical('Keepz order receipt needs review', ['order_id' => (int) $locked->attribute_id, 'payment_id' => (string) $locked->id, 'reason' => $reviewReason]);
            }
            $locked->additional_data = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $locked->saveOrFail();
            if ($reviewReason) {
                return;
            }
            if ($fulfill !== null) {
                $fulfill($locked);
            } else {
                order_place($locked);
            }
            $order->refresh();
            if ($order->payment_status === 'paid') {
                $this->reservations->clearPaidCart($order);
                if (!empty($metadata['keepz_card_choice']['save'])) {
                    DB::afterCommit(static function () use ($locked): void {
                        try {
                            ImportKeepzSavedCard::dispatch((string) $locked->id);
                        } catch (\Throwable $exception) {
                            Log::warning('Keepz saved card import could not be queued', [
                                'payment_id' => (string) $locked->id,
                                'exception_type' => get_class($exception),
                            ]);
                        }
                    });
                }
            }
        }, 1);
    }
}
