<?php

namespace App\Support\Payment;

final class KeepzHostedDeclineTrial
{
    public static function omitFailureRedirect(
        bool $enabled,
        bool $liveGateway,
        string $environment,
        string $paymentType,
        bool $hostedCheckout
    ): bool {
        return $enabled && !$liveGateway && $hostedCheckout
            && in_array($environment, ['local', 'testing', 'staging'], true)
            && in_array($paymentType, ['order', 'order_place'], true);
    }
}
