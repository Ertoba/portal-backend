<?php

namespace Tests\Unit;

use App\Support\Payment\KeepzHostedDeclineTrial;
use PHPUnit\Framework\TestCase;

final class KeepzHostedDeclineTrialTest extends TestCase
{
    public function test_only_opted_in_hosted_customer_orders_in_sandbox_omit_the_failure_redirect(): void
    {
        $this->assertTrue(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, false, 'staging', 'order', true));
        $this->assertTrue(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, false, 'testing', 'order_place', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(false, false, false, 'staging', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, true, 'staging', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, false, 'production', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, false, 'live', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, false, 'staging', 'wallet', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, false, 'staging', 'order', false));
    }
    public function test_live_checkout_requires_its_own_explicit_opt_in(): void
    {
        $this->assertTrue(KeepzHostedDeclineTrial::omitFailureRedirect(false, true, true, 'live', 'order', true));
        $this->assertTrue(KeepzHostedDeclineTrial::omitFailureRedirect(false, true, true, 'production', 'order_place', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(true, false, true, 'live', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(false, true, false, 'live', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(false, true, true, 'staging', 'order', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(false, true, true, 'live', 'wallet', true));
        $this->assertFalse(KeepzHostedDeclineTrial::omitFailureRedirect(false, true, true, 'live', 'order', false));
    }
}
