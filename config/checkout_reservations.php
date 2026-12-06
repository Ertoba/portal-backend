<?php

return [
    // Application reservation policy, NOT a guarantee of Keepz validity/expiry.
    'enabled' => env('CHECKOUT_RESERVATIONS_ENABLED', true),
    'minutes' => (int) env('CHECKOUT_RESERVATION_MINUTES', 15),
    'lease_seconds' => 600,
    'retry_seconds' => 60,
    'max_retry_seconds' => 3600,
    'batch_size' => 10,
    'batch_seconds' => 240,
    'reconcile_seconds' => 120,
    'max_attempts_per_order' => 20,
];
