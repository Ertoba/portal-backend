<?php

namespace App\Support\Payment;

use App\Models\PaymentRequest;

/** Conservative local interpretation of previously verified gateway evidence. */
final class KeepzAttemptState
{
    public static function reviewRequired(PaymentRequest $payment): bool
    {
        $metadata = self::metadata($payment);
        if (!empty($metadata['keepz_settlement_review_required'])) {
            return true;
        }
        foreach (['keepz_failure_status', 'keepz_recovery_terminal_status'] as $key) {
            if (str_contains(strtolower((string) ($metadata[$key] ?? '')), 'refund')) {
                return true;
            }
        }
        return false;
    }

    public static function verifiedTerminal(PaymentRequest $payment): bool
    {
        $metadata = self::metadata($payment);
        if ((bool) $payment->is_paid || self::reviewRequired($payment)) {
            return false;
        }
        foreach (['keepz_recovery_terminal_status', 'keepz_failure_status'] as $key) {
            $status = strtolower(trim((string) ($metadata[$key] ?? '')));
            if (in_array($status, ['failed', 'failure', 'canceled', 'cancelled', 'expired'], true)
                && (!empty($metadata['keepz_recovery_terminal_at']) || !empty($metadata['keepz_failure_handled']))) {
                return true;
            }
        }
        return false;
    }

    public static function closedForReplacement(PaymentRequest $payment): bool
    {
        $metadata = self::metadata($payment);
        // A failure-handled marker is not enough: 6005/not-found also writes it.
        // In-flight creation must finish before a different UUID can be issued.
        return $payment->payment_method === 'keepz' && !(bool) $payment->is_paid
            && empty($metadata['keepz_creation_inflight']) && !self::reviewRequired($payment)
            && self::verifiedTerminal($payment);
    }

    private static function metadata(PaymentRequest $payment): array
    {
        $metadata = json_decode($payment->additional_data ?? '{}', true);
        return is_array($metadata) ? $metadata : [];
    }
}
