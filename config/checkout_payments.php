<?php

return [
    // No wildcard hosts. Add another exact PSP-host only after its sandbox
    // checkout/3DS contract has been verified with Keepz.
    'keepz_checkout_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('KEEPZ_CHECKOUT_ALLOWED_HOSTS', 'app.keepz.me'))))),
    'keepz_hosted_decline_trial' => env('KEEPZ_HOSTED_DECLINE_TRIAL', false),
    'web_origin' => rtrim((string) env('MILI_WEB_ORIGIN', env('APP_URL', 'https://mili.ge')), '/'),
];
