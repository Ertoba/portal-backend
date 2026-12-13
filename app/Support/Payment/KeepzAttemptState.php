<?php

namespace App\Support\Payment;

use App\Models\PaymentRequest;
use Illuminate\Support\Facades\DB;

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

    // Both provider creation calls (direct + hosted fallback) are bounded to
    // 30 seconds each. Leave ample time for a live worker and DB bookkeeping.
    private const CREATION_LEASE_SECONDS = 180;

    public static function allowProviderInspection(PaymentRequest $payment): bool
    {
        $metadata = self::metadata($payment);
        if (empty($metadata['keepz_creation_inflight'])) {
            return true;
        }
        if (!self::creationLeaseExpired($metadata, now()->getTimestamp())) {
            return false;
        }

        return DB::transaction(function () use ($payment): bool {
            $locked = PaymentRequest::query()->whereKey($payment->getKey())->lockForUpdate()->first();
            if (!$locked) {
                return false;
            }
            $current = self::metadata($locked);
            if (!empty($current['keepz_creation_inflight'])) {
                if (!self::creationLeaseExpired($current, now()->getTimestamp())) {
                    return false;
                }
                // Never treat a lost create response as a payment refusal.
                // Keep the same attempt UUID; status by that UUID is authoritative.
                $current['keepz_creation_inflight'] = false;
                $current['keepz_creation_unknown'] = true;
                $current['keepz_creation_interrupted_at'] = now()->toIso8601String();
                $locked->additional_data = json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 512);
                $locked->saveOrFail();
            }
            $payment->additional_data = $locked->additional_data;
            return true;
        }, 1);
    }

    public static function creationWasInterrupted(PaymentRequest $payment): bool
    {
        $metadata = self::metadata($payment);
        return !empty($metadata['keepz_creation_interrupted_at']);
    }

    private static function creationLeaseExpired(array $metadata, int $now): bool
    {
        $value = $metadata['keepz_creation_started_at'] ?? null;
        $started = is_string($value) && $value !== '' ? strtotime($value) : false;
        // Legacy or malformed timestamps need manual reconciliation.
        return $started !== false && $started <= $now - self::CREATION_LEASE_SECONDS;
    }

    private static function metadata(PaymentRequest $payment): array
    {
        $metadata = json_decode($payment->additional_data ?? '{}', true);
        return is_array($metadata) ? $metadata : [];
    }
}
