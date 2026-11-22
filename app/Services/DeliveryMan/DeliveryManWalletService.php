<?php

namespace App\Services\DeliveryMan;

use App\Models\DeliveryMan;
use App\Models\DeliveryManWallet;
use App\Models\PaymentRequest;
use App\Services\BaseService;
use App\Services\KeepzGatewayLifecycleService;
use App\Support\Payment\KeepzCashCollectionSettlement;
use App\Traits\Payment\PaymentRedirectLinkTrait;
use Illuminate\Pagination\LengthAwarePaginator;

class DeliveryManWalletService extends BaseService
{
    use PaymentRedirectLinkTrait;

    public function collectCashPaymentLink(DeliveryMan $deliveryMan, array $data = []): ?string
    {
        return $this->paymentRedirectLink($deliveryMan, [
            'success_hook' => 'collect_cash_success',
            'failure_hook' => 'collect_cash_fail',
            'payment_method' => $data['payment_gateway'] ?? null,
            'payment_platform' => 'app',
            'receiver_id' => '100',
            'receiver_name' => 'Admin',
            'payer_name' => $deliveryMan->f_name,
            'amount' => $data['amount'] ?? null,
            'callback' => $data['callback'] ?? null,
            'attribute' => $deliveryMan->is_ride == 1 ? 'rider_collect_cash_payments' : 'deliveryman_collect_cash_payments',
            'attribute_id' => $deliveryMan->id,
            'additional_data' => ($data['payment_gateway'] ?? null) === 'keepz'
                ? ['cash_collection_verification_version' => 1]
                : [],
        ]);
    }

    public function cashPaymentReference(DeliveryMan $deliveryMan, ?string $redirectLink): ?PaymentRequest
    {
        parse_str((string) parse_url((string) $redirectLink, PHP_URL_QUERY), $query);

        return $this->ownedCashPayment($deliveryMan, $query['payment_id'] ?? null);
    }

    public function ownedCashPayment(DeliveryMan $deliveryMan, mixed $paymentId): ?PaymentRequest
    {
        if (! is_string($paymentId) || ! \Illuminate\Support\Str::isUuid($paymentId)) {
            return null;
        }

        return PaymentRequest::query()
            ->whereKey($paymentId)
            ->where('payment_method', 'keepz')
            ->where('payer_id', $deliveryMan->id)
            ->where('attribute_id', $deliveryMan->id)
            ->where('attribute', $deliveryMan->is_ride == 1 ? 'rider_collect_cash_payments' : 'deliveryman_collect_cash_payments')
            ->where('success_hook', 'collect_cash_success')
            ->first();
    }

    /** Read only: payment callbacks, never a status poll, update the ledger. */
    public function cashPaymentStatus(PaymentRequest $payment): array
    {
        $paid = (bool) $payment->is_paid;
        $settled = $paid && KeepzCashCollectionSettlement::hasReceipt($payment);
        $metadata = json_decode($payment->additional_data ?? '[]', true);
        // Refund states imply money was paid before. Never treat them as an
        // unpaid decline that permits another transfer merely because a local
        // paid flag is stale or incomplete.
        $unpaidTerminal = in_array(strtolower((string) ($metadata['keepz_failure_status'] ?? '')), [
            'failed', 'failure', 'canceled', 'cancelled', 'expired', 'provider_order_absent',
        ], true);
        $failed = ! $paid && ! empty($metadata['keepz_failure_handled']) && $unpaidTerminal;

        return [
            'payment_id' => (string) $payment->id,
            'status' => $settled ? 'success' : ($failed ? 'failed' : 'pending'),
            'is_paid' => $paid,
            'is_settled' => $settled,
        ];
    }

    /** Closing a modal is not proof that the provider stopped taking money. */
    public function cancelCashPayment(PaymentRequest $payment): array
    {
        $status = $this->cashPaymentStatus($payment);
        if ($status['status'] === 'pending' && ! $status['is_paid']) {
            try {
                app(KeepzGatewayLifecycleService::class)->cancel($payment);
            } catch (\Throwable $exception) {
                // Unknown cancellation must retain the session, not permit a
                // second transfer while the first could still be processing.
                \Illuminate\Support\Facades\Log::warning('Cash payment cancellation could not be verified', [
                    'payment_id' => (string) $payment->id,
                ]);
            }
            $payment = $payment->fresh() ?? $payment;
            $status = $this->cashPaymentStatus($payment);
        }

        return $status + ['cancellation_confirmed' => $status['status'] === 'failed'];
    }

    public function adjust(mixed $deliveryManId): array
    {
        $wallet = $this->findOrNew($deliveryManId);
        $walletEarning = round($wallet->total_earning - ($wallet->total_withdrawn + $wallet->pending_withdraw), 8);

        if ($wallet->collected_cash == 0 || $walletEarning == 0) {
            return ['status_code' => 201, 'message' => translate('Already adjusted')];
        }

        $isPartial = $wallet->collected_cash - $walletEarning > 0;
        $amount = $isPartial ? $walletEarning : $wallet->collected_cash;

        $wallet->total_withdrawn = $wallet->total_withdrawn + $amount;
        $wallet->collected_cash = $isPartial ? $wallet->collected_cash - $walletEarning : 0;
        $wallet->save();

        app(ProvideDMEarningService::class)->recordAdjustment($deliveryManId, $amount, $isPartial);

        return ['status_code' => 200, 'message' => translate('Deliveryman wallet adjustment successful')];
    }

    public function getProvidedEarningList(array $filters = [], array $paginate = []): LengthAwarePaginator
    {
        return app(ProvideDMEarningService::class)->getAdjustmentList($filters, $paginate);
    }

    public function findOrNew(mixed $deliveryManId): DeliveryManWallet
    {
        return DeliveryManWallet::firstOrNew(['delivery_man_id' => $deliveryManId]);
    }
}
