<?php

namespace App\Support\Payment;

final class KeepzHostedDeclineTrial
{
    public static function omitFailureRedirect(
        bool $sandboxOptIn,
        bool $liveOptIn,
        bool $liveGateway,
        string $environment,
        string $paymentType,
        bool $hostedCheckout
    ): bool {
        if (!$hostedCheckout || !in_array($paymentType, ['order', 'order_place'], true)) {
            return false;
        }

        return $liveGateway
            ? $liveOptIn && in_array($environment, ['live', 'production'], true)
            : $sandboxOptIn && in_array($environment, ['local', 'testing', 'staging'], true);
    }
}
