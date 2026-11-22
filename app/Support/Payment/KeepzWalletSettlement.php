<?php

namespace App\Support\Payment;

use App\Models\PaymentRequest;
use App\Models\WalletPayment;
use App\Models\WalletTransaction;
use App\Services\Payment\WalletTransactionService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Exact-request, idempotent wallet credit. Redirect parameters are never inputs. */
final class KeepzWalletSettlement
{
    public static function handles(PaymentRequest $payment): bool
    {
        return $payment->payment_method === 'keepz'
            && $payment->attribute === 'wallet_payments'
            && $payment->success_hook === 'wallet_success'
            && $payment->failure_hook === 'wallet_failed';
    }

    public static function reference(PaymentRequest $payment): string
    {
        return 'keepz:'.$payment->id;
    }

    public static function matches(PaymentRequest $payment, WalletPayment $wallet): bool
    {
        return self::handles($payment)
            && (string) $payment->attribute_id === (string) $wallet->id
            && (string) $payment->payer_id === (string) $wallet->user_id
            && is_numeric($payment->payment_amount)
            && (float) $payment->payment_amount > 0
            && abs((float) $payment->payment_amount - (float) $wallet->amount) < 0.00001;
    }

    public static function creditProof(PaymentRequest $payment, WalletPayment $wallet): ?WalletTransaction
    {
        if (! self::matches($payment, $wallet) || (int) $payment->is_paid !== 1) {
            return null;
        }

        $rows = WalletTransaction::where('reference', self::reference($payment))->get();
        if ($rows->count() !== 1) {
            return null;
        }
        $row = $rows->first();

        return (string) $row->user_id === (string) $wallet->user_id
            && $row->transaction_type === 'add_fund'
            && is_string($row->transaction_id) && $row->transaction_id !== ''
            && abs((float) $row->credit - (float) $payment->payment_amount) < 0.00001
            && abs((float) $row->debit) < 0.00001
                ? $row : null;
    }

    /** Returns a transaction only for a newly credited payment (notifications once). */
    public function settle(PaymentRequest $input): ?WalletTransaction
    {
        return DB::transaction(function () use ($input): ?WalletTransaction {
            $payment = PaymentRequest::whereKey($input->id)->lockForUpdate()->first();
            if (! $payment || (int) $payment->is_paid !== 1) {
                return null;
            }
            $wallet = WalletPayment::whereKey($payment->attribute_id)->lockForUpdate()->first();
            if (! $wallet || ! self::matches($payment, $wallet)) {
                throw new RuntimeException('Keepz wallet payment identity mismatch.');
            }
            // The provider-paid flag is set only by the existing verified gateway
            // finalizers. Locking the user also serializes two distinct top-ups.
            if (! DB::table('users')->where('id', $wallet->user_id)->lockForUpdate()->first()) {
                throw new RuntimeException('Keepz wallet customer is missing.');
            }
            $existing = self::creditProof($payment, $wallet);
            if ($existing) {
                if ($wallet->payment_status !== 'success') {
                    $wallet->payment_status = 'success';
                    $wallet->payment_method = 'keepz';
                    $wallet->save();
                }

                return null;
            }
            // Never credit a historic successful wallet record again merely
            // because old versions did not record an exact-request reference.
            if ($wallet->payment_status === 'success') {
                return null;
            }
            if (WalletTransaction::where('reference', self::reference($payment))->exists()) {
                throw new RuntimeException('Keepz wallet ledger proof is inconsistent.');
            }
            $recorded = app(WalletTransactionService::class)->recordWalletTransaction(
                $wallet->user_id, (float) $payment->payment_amount, 'add_fund', self::reference($payment)
            );
            $proof = $recorded ? self::creditProof($payment, $wallet) : null;
            if (! $proof) {
                // Roll back the entire transaction, including any nested credit,
                // if the ledger and account update did not complete together.
                throw new RuntimeException('Keepz wallet credit was not confirmed.');
            }
            $wallet->payment_status = 'success';
            $wallet->payment_method = 'keepz';
            $wallet->save();

            return $proof;
        }, 3);
    }
}
