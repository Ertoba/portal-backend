<?php

namespace App\Services\Payment;

use App\Models\PaymentRequest;
use App\Models\WalletPayment;
use App\Support\Payment\KeepzWalletSettlement;
use Illuminate\Support\Str;

final class WalletPaymentStatusService
{
    /** Read-only: only the verified gateway callback can credit a wallet. */
    public function status(mixed $userId, string $paymentId): ?array
    {
        if (! $userId || ! Str::isUuid($paymentId)) {
            return null;
        }
        $payment = PaymentRequest::whereKey($paymentId)->where('payer_id', $userId)->first();
        $wallet = $payment ? WalletPayment::find($payment->attribute_id) : null;
        if (! $payment || ! $wallet || ! KeepzWalletSettlement::matches($payment, $wallet)) {
            return null;
        }
        $credited = $wallet->payment_status === 'success'
            && KeepzWalletSettlement::creditProof($payment, $wallet) !== null;
        $metadata = json_decode($payment->additional_data ?? '{}', true) ?: [];
        $terminal = (int) $payment->is_paid !== 1 && (
            isset($metadata['keepz_failure_handled']) || isset($metadata['keepz_recovery_terminal_at'])
        );

        return [
            'payment_id' => (string) $payment->id,
            'state' => $credited ? 'paid' : ((int) $payment->is_paid === 1 ? 'settlement_pending' : ($terminal ? 'terminal' : 'active')),
            'wallet_credit_confirmed' => $credited,
            'wallet_payment_status' => $wallet->payment_status,
        ];
    }
}
