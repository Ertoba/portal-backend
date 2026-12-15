<?php

namespace Tests\Unit;

use App\Support\Payment\KeepzHostedDeclineTrial;
use PHPUnit\Framework\TestCase;

final class KeepzHostedDeclineTrialTest extends TestCase
{
    public function test_only_opted_in_hosted_customer_orders_in_sandbox_omit_the_failure_redirect(): void
    {
        $this->assertTrue(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, 'staging', 'order', true));
        $this->assertTrue(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, 'testing', 'order_place', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(false, false, 'staging', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, true, 'staging', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, 'production', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, 'live', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, 'staging', 'wallet', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, 'staging', 'order', false));
    }
}
