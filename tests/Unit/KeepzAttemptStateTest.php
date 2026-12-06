<?php

namespace Tests\Unit;

use App\Models\PaymentRequest;
use App\Support\Payment\KeepzAttemptState;
use Tests\TestCase;

final class KeepzAttemptStateTest extends TestCase
{
    private function payment(array $metadata, bool $paid = false): PaymentRequest
    {
        return (new PaymentRequest())->forceFill(['payment_method' => 'keepz', 'is_paid' => $paid,
            'additional_data' => json_encode($metadata)]);
    }

    public function test_absence_and_unknown_creation_never_authorize_a_replacement(): void
    {
        foreach ([[], ['keepz_failure_handled' => 'marker'],
            ['keepz_failure_handled' => 'marker', 'keepz_failure_status' => 'provider_order_absent'],
            ['keepz_failure_handled' => 'marker', 'keepz_failure_status' => 'provider_order_absent', 'keepz_creation_unknown' => true],
            ['keepz_intent_prepared_at' => 'marker']] as $metadata) {
            $this->assertFalse(KeepzAttemptState::closedForReplacement($this->payment($metadata)));
        }
    }

    public function test_only_verified_unpaid_terminal_attempts_are_replaceable(): void
    {
        foreach (['failed', 'failure', 'canceled', 'cancelled', 'expired'] as $status) {
            $metadata = ['keepz_failure_handled' => 'marker', 'keepz_failure_status' => $status];
            $this->assertTrue(KeepzAttemptState::closedForReplacement($this->payment($metadata)));
            $this->assertFalse(KeepzAttemptState::closedForReplacement($this->payment($metadata, true)));
            $this->assertFalse(KeepzAttemptState::closedForReplacement($this->payment($metadata + ['keepz_creation_inflight' => true])));
        }
    }

    public function test_refund_and_receipt_review_override_terminal_markers(): void
    {
        foreach ([['keepz_settlement_review_required' => 'paid_after_release'],
            ['keepz_recovery_terminal_status' => 'refund_requested'],
            ['keepz_recovery_terminal_status' => 'refunded_by_operator']] as $review) {
            $payment = $this->payment($review + ['keepz_failure_status' => 'canceled', 'keepz_failure_handled' => 'marker']);
            $this->assertTrue(KeepzAttemptState::reviewRequired($payment));
            $this->assertFalse(KeepzAttemptState::closedForReplacement($payment));
        }
    }
}
