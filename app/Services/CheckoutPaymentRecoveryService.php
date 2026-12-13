<?php

namespace App\Services;

use App\CentralLogics\Helpers;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentRequest;
use App\Models\CheckoutStockReservation;
use App\Support\Payment\KeepzAttemptState;
use App\Support\Payment\WebCheckoutAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class CheckoutPaymentRecoveryService
{
    public function __construct(
        private readonly KeepzGatewayLifecycleService $keepzGateway
    ) {
    }

    public function recoverFromEmptyCart(Request $request): ?JsonResponse
    {
        $requestedMethod = (string) $request->input('payment_method');
        if (!in_array($requestedMethod, ['digital_payment', 'cash_on_delivery'], true)) {
            return null;
        }

        $order = $this->findMatchingRecoverableOrder($request);
        if (!$order) {
            return null;
        }

        if ($requestedMethod === 'cash_on_delivery') {
            return $this->switchOrderToCod($request, $order);
        }

        $resolution = $this->prepareOrderForPaymentRetry($order);
        if ($resolution['state'] === 'paid') {
            return $this->errorResponse(
                'order_already_paid',
                __('checkout_recovery.already_paid'),
                409,
                $order
            );
        }

        if ($resolution['state'] !== 'ready') {
            return $this->errorResponse(
                'payment_status_unavailable',
                __('checkout_recovery.payment_unverified'),
                409,
                $order
            );
        }

        return $this->orderResponse($order, [
            'recovered_order' => true,
            'payment_retry_ready' => true,
        ]);
    }

    public function status(Request $request, int $orderId): JsonResponse
    {
        $order = $this->findOwnedOrder($request, $orderId);
        if (!$order) {
            return $this->errorResponse('order_not_found', 'Order not found.', 404);
        }

        if ($this->keepzPayments($order)->contains(fn ($payment) => KeepzAttemptState::reviewRequired($payment))) {
            return $this->reviewResponse($order);
        }

        if ($order->payment_status === 'paid') {
            return response()->json([
                'order_id' => $order->id,
                'state' => 'paid',
                'provider_status' => 'success',
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'order_status' => $order->order_status,
            ]);
        }

        $usesKeepz = in_array($order->payment_method, ['digital_payment', 'keepz'], true);
        $inspection = $this->inspectOrderPayments($order, false);
        $order->refresh();

        if (($inspection['state'] ?? null) === 'review') {
            return $this->reviewResponse($order, $inspection['provider_status'] ?? null);
        }

        if ($inspection['state'] === 'paid' || $order->payment_status === 'paid') {
            return response()->json([
                'order_id' => $order->id,
                'state' => 'paid',
                'provider_status' => 'success',
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'order_status' => $order->order_status,
            ]);
        }

        if (!$usesKeepz
            && !in_array($inspection['state'], ['active', 'unknown', 'blocked'], true)) {
            return response()->json([
                'order_id' => $order->id,
                'state' => 'superseded',
                'provider_status' => $inspection['provider_status'] ?? null,
                'provider_error' => $inspection['error'] ?? null,
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'order_status' => $order->order_status,
            ]);
        }

        $state = $inspection['state'];
        return response()->json([
            'order_id' => $order->id,
            'state' => $state,
            'provider_status' => $inspection['provider_status'] ?? null,
            'provider_error' => $inspection['error'] ?? null,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'order_status' => $order->order_status,
        ], in_array($state, ['unknown', 'blocked', 'review'], true) ? 409 : 200);
    }

    public function prepareRetry(Request $request, int $orderId): JsonResponse
    {
        $order = $this->findOwnedOrder($request, $orderId);
        if (!$order) {
            return $this->errorResponse('order_not_found', 'Order not found.', 404);
        }

        $resumeActive = !WebCheckoutAccess::isWeb($request) && $request->boolean('resume_active');
        $resolution = $this->prepareOrderForPaymentRetry($order, $resumeActive);
        if ($resolution['state'] === 'paid') {
            return $this->errorResponse(
                'order_already_paid',
                __('checkout_recovery.already_paid'),
                409,
                $order
            );
        }

        if ($resolution['state'] === 'active') {
            return response()->json(['order_id' => $order->id, 'state' => 'active']);
        }

        if ($resolution['state'] !== 'ready') {
            return $this->errorResponse(
                'payment_status_unavailable',
                __('checkout_recovery.payment_unverified'),
                409,
                $order
            );
        }

        return response()->json([
            'order_id' => $order->id,
            'state' => 'ready',
            'payment_retry_ready' => true,
        ]);
    }

    public function cancel(Request $request, int $orderId): JsonResponse
    {
        $order = $this->findOwnedOrder($request, $orderId);
        // The new mutation is strict for guests even if the caller omits the
        // web header. Existing mobile endpoints keep their legacy wire contract.
        if (!$order || !WebCheckoutAccess::owns($request, $order)) {
            return $this->errorResponse('checkout_access_required', 'Checkout access could not be verified.', 404);
        }
        $result = app(CheckoutReservationService::class)->cancel($order, ['reason' => 'Customer canceled checkout']);
        return response()->json($result, in_array($result['state'] ?? '', ['canceled', 'paid'], true) ? 200 : 409)
            ->header('Cache-Control', 'no-store, private');
    }

    public function switchToCod(Request $request, int $orderId): JsonResponse
    {
        $order = $this->findOwnedOrder($request, $orderId);
        if (!$order) {
            return $this->errorResponse('order_not_found', 'Order not found.', 404);
        }

        return $this->switchOrderToCod($request, $order);
    }

    public function recoverable(Request $request): JsonResponse
    {
        [$userId, $isGuest] = $this->resolveOwner($request);
        $proofIds = WebCheckoutAccess::isWeb($request) ? WebCheckoutAccess::candidateOrderIds($request) : [];
        if ($userId === null && !$proofIds) {
            return response()->json(['recoverable' => false]);
        }

        $query = Order::withoutGlobalScopes()
            ->where(function ($query) use ($userId, $isGuest, $proofIds) {
                $query->where(function ($owner) use ($userId, $isGuest) {
                    $owner->where('user_id', $userId ?? '__none__')->where('is_guest', $isGuest);
                });
                if ($proofIds) $query->orWhereIn('id', $proofIds);
            })
            ->whereIn('payment_method', ['digital_payment', 'keepz'])
            ->where('payment_status', 'unpaid')
            ->whereIn('order_status', ['failed', 'pending'])
            ->withoutClosedCheckoutReservation()
            ->where('created_at', '>=', now()->subDay())
            ->latest();

        $moduleId = $this->moduleId($request);
        if ($moduleId !== null) {
            $query->where('module_id', $moduleId);
        }

        foreach ($query->limit(5)->get() as $order) {
            if (WebCheckoutAccess::isWeb($request) && !WebCheckoutAccess::owns($request, $order)) {
                continue;
            }
            if ($this->hasKeepzPayment($order)) {
                return response()->json([
                    'recoverable' => true,
                    'order_id' => $order->id,
                    'order_amount' => (float) $order->order_amount,
                    'order_status' => $order->order_status,
                    'payment_status' => $order->payment_status,
                    'store_id' => $order->store_id,
                    'module_id' => $order->module_id,
                    'created_at' => optional($order->created_at)->toIso8601String(),
                ]);
            }
        }

        return response()->json(['recoverable' => false]);
    }

    private function switchOrderToCod(Request $request, Order $order): JsonResponse
    {
        if ($order->payment_status === 'paid') {
            return $this->errorResponse(
                'order_already_paid',
                __('checkout_recovery.already_paid'),
                409,
                $order
            );
        }

        if (!in_array($order->payment_method, ['digital_payment', 'keepz'], true)) {
            if ($order->payment_method === 'cash_on_delivery') {
                return $this->orderResponse($order, ['switched_to_cod' => true]);
            }
            return $this->errorResponse(
                'payment_method_not_switchable',
                'This payment method cannot be changed to cash on delivery.',
                409,
                $order
            );
        }

        $resolution = $this->prepareOrderForPaymentRetry($order);
        if ($resolution['state'] === 'paid') {
            return $this->errorResponse(
                'order_already_paid',
                __('checkout_recovery.already_paid'),
                409,
                $order
            );
        }

        if ($resolution['state'] !== 'ready') {
            return $this->errorResponse(
                'payment_status_unavailable',
                __('checkout_recovery.payment_unverified'),
                409,
                $order
            );
        }

        try {
            $transition = DB::transaction(function () use ($order, $resolution) {
                $lockedOrder = Order::withoutGlobalScopes()->lockForUpdate()->find($order->id);
                if (!$lockedOrder) {
                    return ['state' => 'missing'];
                }

                if ($lockedOrder->payment_status === 'paid') {
                    return ['state' => 'paid', 'order' => $lockedOrder];
                }

                // Verification intentionally finishes before this transaction.
                // Expiry, cancellation or a new payment may have won the gap;
                // never revive an order whose inventory has been released.
                $reservation = Schema::hasTable('checkout_stock_reservations')
                    ? CheckoutStockReservation::where('order_id', $lockedOrder->id)->lockForUpdate()->first()
                    : null;
                if (!in_array($lockedOrder->payment_method, ['digital_payment', 'keepz'], true)
                    || $lockedOrder->payment_status !== 'unpaid'
                    || !in_array($lockedOrder->order_status, ['pending', 'failed'], true)
                    || $lockedOrder->canceled !== null || $lockedOrder->confirmed !== null
                    || $lockedOrder->accepted !== null || $lockedOrder->processing !== null
                    || $lockedOrder->delivered !== null
                    || ($reservation && ($reservation->status !== 'reserved'
                        || $reservation->restored_at !== null || $reservation->cancel_requested_at !== null
                        || !$reservation->expires_at?->isFuture()))) {
                    return ['state' => 'blocked', 'order' => $lockedOrder];
                }

                $attempts = PaymentRequest::query()->whereIn('attribute', ['order', 'order_place'])
                    ->where('attribute_id', $lockedOrder->id)->orderBy('id')->lockForUpdate()->get();
                $actualIds = $attempts->map(fn ($payment) => (string) $payment->id)->all();
                $verifiedIds = $resolution['verified_attempt_ids'] ?? [];
                sort($verifiedIds, SORT_STRING);
                if ($actualIds !== $verifiedIds || $attempts->contains(fn ($payment) =>
                    $payment->payment_method !== 'keepz' || (bool) $payment->is_paid
                    || !KeepzAttemptState::closedForReplacement($payment))) {
                    return ['state' => 'blocked', 'order' => $lockedOrder];
                }

                $lockedOrder->payment_method = 'cash_on_delivery';
                $lockedOrder->payment_status = 'unpaid';
                $lockedOrder->order_status = 'pending';
                $lockedOrder->failed = null;
                $lockedOrder->pending = $lockedOrder->pending ?: now();
                $lockedOrder->saveOrFail();

                OrderPayment::where('order_id', $lockedOrder->id)
                    ->where('payment_status', 'unpaid')
                    ->update(['payment_method' => 'cash_on_delivery']);

                return ['state' => 'switched', 'order' => $lockedOrder];
            }, 1);
        } catch (Throwable $exception) {
            Log::error('Failed to switch recovered order to COD', [
                'order_id' => $order->id,
                'exception' => $exception->getMessage(),
            ]);
            return $this->errorResponse(
                'cod_switch_failed',
                'The payment method could not be changed.',
                500,
                $order
            );
        }

        if (($transition['state'] ?? null) === 'missing') {
            return $this->errorResponse('order_not_found', 'Order not found.', 404);
        }

        $order = $transition['order'] ?? $order;
        if (($transition['state'] ?? null) === 'paid') {
            return $this->errorResponse(
                'order_already_paid',
                'This order has already been paid.',
                409,
                $order
            );
        }

        if (($transition['state'] ?? null) !== 'switched') {
            return $this->errorResponse('payment_status_unavailable', 'The order or payment changed. Please check its status.', 409, $order);
        }

        try {
            app(Helpers::class)->send_order_notification($order);
        } catch (Throwable $exception) {
            Log::warning('Recovered COD order notification failed', [
                'order_id' => $order->id,
                'exception' => $exception->getMessage(),
            ]);
        }

        return $this->orderResponse($order, [
            'recovered_order' => true,
            'switched_to_cod' => true,
        ]);
    }

    private function prepareOrderForPaymentRetry(Order $order, bool $resumeActive = false): array
    {
        return DB::transaction(function () use ($order, $resumeActive): array {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();
            if (!$locked) {
                return ['state' => 'blocked'];
            }
            return $this->prepareLockedOrderForPaymentRetry($locked, $resumeActive);
        }, 1);
    }

    private function prepareLockedOrderForPaymentRetry(Order $order, bool $resumeActive): array
    {
        if ($order->payment_status === 'paid') {
            return ['state' => 'paid'];
        }

        // Only unresolved checkout orders may enter payment recovery.
        // A canceled or progressed order must never start another payment.
        if (!in_array($order->order_status, ['pending', 'failed'], true) || $order->canceled !== null
            || (Schema::hasTable('checkout_stock_reservations')
                && CheckoutStockReservation::where('order_id', $order->id)->closedForPayment()->exists())) {
            return ['state' => 'blocked'];
        }

        $inspection = $this->inspectOrderPayments($order, !$resumeActive);
        if (in_array($inspection['state'], ['paid', 'ready'], true)
            || ($resumeActive && $inspection['state'] === 'active')) {
            return $inspection;
        }

        return ['state' => 'blocked'];
    }

    private function inspectOrderPayments(Order $order, bool $cancelActive): array
    {
        if ($order->payment_status === 'paid') {
            return ['state' => 'paid', 'provider_status' => 'success', 'error' => null];
        }

        $payments = $this->keepzPayments($order);
        if ($payments->isEmpty()) {
            return ['state' => 'ready', 'provider_status' => null, 'error' => null];
        }

        $lastProviderStatus = null;
        $lastError = null;
        $activeResult = null;
        $blockingResult = null;

        foreach ($payments as $payment) {
            if (KeepzAttemptState::reviewRequired($payment)) {
                return ['state' => 'review', 'provider_status' => null, 'error' => 'settlement_requires_review'];
            }
            if (KeepzAttemptState::rejectedBeforeDispatch($payment)) {
                $lastError ??= 'split_unavailable';
                continue;
            }
            if (!KeepzAttemptState::allowProviderInspection($payment)) {
                $blockingResult ??= ['state' => $cancelActive ? 'blocked' : 'unknown', 'provider_status' => null, 'error' => 'creation_inflight'];
                continue;
            }
            $inspection = $this->keepzGateway->inspect($payment);
            $this->logLifecycleResult($order, $payment, 'inspect', $inspection);
            $lastProviderStatus = $inspection['provider_status'] ?? $lastProviderStatus;
            $lastError = $inspection['error'] ?? $lastError;

            if ($inspection['state'] === 'paid') {
                return $inspection;
            }

            $providerStatus = strtolower((string) ($inspection['provider_status'] ?? ''));
            if (($inspection['state'] ?? null) === 'review' || str_contains($providerStatus, 'refund')) {
                return ['state' => 'review', 'provider_status' => $providerStatus ?: null, 'error' => 'settlement_requires_review'];
            }
            if ($inspection['state'] === 'absent') {
                $blockingResult ??= ['state' => $cancelActive ? 'blocked' : 'unknown', 'provider_status' => null, 'error' => 'creation_unverified'];
                continue;
            }
            if ($inspection['state'] === 'terminal'
                && in_array($providerStatus, ['failed', 'failure', 'canceled', 'cancelled', 'expired'], true)) {
                continue;
            }

            if ($inspection['state'] === 'active') {
                if (!$cancelActive) {
                    if ($activeResult !== null) {
                        $blockingResult ??= ['state' => 'unknown', 'provider_status' => null, 'error' => 'multiple_active_attempts'];
                    }
                    if ($providerStatus === 'initial' && KeepzAttemptState::creationWasInterrupted($payment)) {
                        $inspection['error'] = 'creation_interrupted';
                    }
                    $activeResult = $inspection;
                    continue;
                }

                if (KeepzAttemptState::creationWasInterrupted($payment) && $providerStatus !== 'initial') {
                    // A retry offered for an unstarted hosted flow must not
                    // interrupt a payment that moved to processing in the meantime.
                    $blockingResult ??= ['state' => 'blocked', 'provider_status' => $providerStatus ?: null, 'error' => 'payment_in_progress'];
                    continue;
                }

                $cancellation = $this->keepzGateway->cancel($payment);
                $this->logLifecycleResult($order, $payment, 'cancel', $cancellation);

                if ($cancellation['state'] === 'paid') {
                    return $cancellation;
                }

                $cancellationStatus = strtolower((string) ($cancellation['provider_status'] ?? ''));
                if (($cancellation['state'] ?? null) === 'review' || str_contains($cancellationStatus, 'refund')) {
                    return ['state' => 'review', 'provider_status' => $cancellationStatus ?: null, 'error' => 'settlement_requires_review'];
                }
                if ($cancellation['state'] === 'terminal'
                    && in_array($cancellationStatus, ['failed', 'failure', 'canceled', 'cancelled', 'expired'], true)) {
                    continue;
                }

                $blockingResult ??= [
                    'state' => 'blocked',
                    'provider_status' => $cancellation['provider_status'] ?? null,
                    'error' => $cancellation['error'] ?? 'cancel_failed',
                ];
                continue;
            }

            $blockingResult ??= [
                'state' => $cancelActive ? 'blocked' : 'unknown',
                'provider_status' => $inspection['provider_status'] ?? null,
                'error' => $inspection['error'] ?? 'status_unavailable',
            ];
        }

        if ($blockingResult !== null) {
            return $blockingResult;
        }

        if ($activeResult !== null) {
            return $activeResult;
        }

        return [
            'state' => 'ready',
            'provider_status' => $lastProviderStatus,
            'error' => $lastError,
            'verified_attempt_ids' => $payments->map(fn ($payment) => (string) $payment->id)->sort(SORT_STRING)->values()->all(),
        ];
    }

    private function reviewResponse(Order $order, ?string $providerStatus = null): JsonResponse
    {
        return response()->json([
            'order_id' => $order->id, 'state' => 'review', 'provider_status' => $providerStatus,
            'provider_error' => 'settlement_requires_review', 'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method, 'order_status' => $order->order_status,
        ], 409)->header('Cache-Control', 'no-store, private');
    }

    private function logLifecycleResult(
        Order $order,
        PaymentRequest $payment,
        string $action,
        array $result
    ): void {
        Log::info('Keepz checkout recovery decision', [
            'order_id' => $order->id,
            'payment_request_id' => $payment->id,
            'action' => $action,
            'state' => $result['state'] ?? null,
            'provider_status' => $result['provider_status'] ?? null,
            'error' => $result['error'] ?? null,
            'status_code' => data_get($result, 'payload.statusCode'),
            'exception_group' => data_get($result, 'payload.exceptionGroup'),
        ]);
    }

    private function findMatchingRecoverableOrder(Request $request): ?Order
    {
        [$userId, $isGuest] = $this->resolveOwner($request);
        if ($userId === null) {
            return null;
        }

        $query = Order::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->where('is_guest', $isGuest)
            ->whereIn('payment_method', ['digital_payment', 'keepz'])
            ->where('payment_status', 'unpaid')
            ->whereIn('order_status', ['failed', 'pending'])
            ->withoutClosedCheckoutReservation()
            ->where('created_at', '>=', now()->subHours(2))
            ->latest();

        $moduleId = $this->moduleId($request);
        if ($moduleId !== null) {
            $query->where('module_id', $moduleId);
        }

        if ($request->filled('store_id')) {
            $query->where('store_id', (int) $request->input('store_id'));
        }

        if ($request->filled('order_type')) {
            $query->where('order_type', (string) $request->input('order_type'));
        }

        if ($request->filled('order_amount')) {
            $amount = (float) $request->input('order_amount');
            $query->whereBetween('order_amount', [$amount - 0.02, $amount + 0.02]);
        }

        foreach ($query->limit(5)->get() as $order) {
            if (WebCheckoutAccess::isWeb($request) && !WebCheckoutAccess::owns($request, $order)) {
                continue;
            }
            if ($order->order_type === 'parcel') {
                continue;
            }
            if ($this->hasKeepzPayment($order)) {
                return $order;
            }
        }

        return null;
    }

    private function findOwnedOrder(Request $request, int $orderId): ?Order
    {
        if (WebCheckoutAccess::isWeb($request)) {
            $order = Order::withoutGlobalScopes()->find($orderId);
            return $order && WebCheckoutAccess::owns($request, $order) ? $order : null;
        }
        [$userId, $isGuest] = $this->resolveOwner($request);
        if ($userId === null) {
            return null;
        }

        $order = Order::withoutGlobalScopes()
            ->where('id', $orderId)
            ->where('user_id', $userId)
            ->where('is_guest', $isGuest)
            ->first();
        if ($order && WebCheckoutAccess::isWeb($request) && !WebCheckoutAccess::owns($request, $order)) {
            return null;
        }
        return $order;
    }

    private function keepzPayments(Order $order)
    {
        return PaymentRequest::whereIn('attribute', ['order', 'order_place'])
            ->where('attribute_id', $order->id)
            ->where('payment_method', 'keepz')
            ->latest()
            ->get();
    }

    private function hasKeepzPayment(Order $order): bool
    {
        return PaymentRequest::whereIn('attribute', ['order', 'order_place'])
            ->where('attribute_id', $order->id)
            ->where('payment_method', 'keepz')
            ->exists();
    }

    private function resolveOwner(Request $request): array
    {
        $user = $request->input('user');
        if (!$user && $request->header('Authorization') && $request->header('Authorization') !== 'Bearer null') {
            $user = auth('api')->user();
        }

        if ($user) {
            return [(string) $user->id, 0];
        }

        $guestId = $request->input('guest_id', $request->query('guest_id'));
        if ($guestId === null || $guestId === '') {
            return [null, 1];
        }

        return [(string) $guestId, 1];
    }

    private function moduleId(Request $request): ?int
    {
        $header = $request->header('moduleId');
        if ($header === null || $header === '') {
            return null;
        }

        $moduleId = getModuleId($header);
        return $moduleId ? (int) $moduleId : null;
    }

    private function orderResponse(Order $order, array $extra = []): JsonResponse
    {
        return response()->json(array_merge([
            'message' => translate('messages.order_placed_successfully'),
            'order_id' => $order->id,
            'total_ammount' => (float) $order->order_amount,
            'status' => $order->order_status,
            'payment_status' => $order->payment_status,
            'created_at' => $order->created_at,
            'user_id' => (int) $order->user_id,
        ], $extra));
    }

    private function errorResponse(
        string $code,
        string $message,
        int $status,
        ?Order $order = null
    ): JsonResponse {
        $payload = [
            'message' => $message,
            'errors' => [[
                'code' => $code,
                'message' => $message,
            ]],
        ];

        if ($order) {
            $payload['order_id'] = $order->id;
            $payload['payment_status'] = $order->payment_status;
            $payload['order_status'] = $order->order_status;
        }

        return response()->json($payload, $status);
    }
}
