<?php

return [
    // No wildcard hosts. Add another exact PSP-host only after its sandbox
    // checkout/3DS contract has been verified with Keepz.
    'keepz_checkout_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('KEEPZ_CHECKOUT_ALLOWED_HOSTS', 'app.keepz.me'))))),
    'keepz_hosted_decline_trial' => env('KEEPZ_HOSTED_DECLINE_TRIAL', false),
    // Explicit opt-in: only new hosted customer orders on live Keepz are affected.
    'keepz_stay_on_decline_live' => env('KEEPZ_STAY_ON_DECLINE_LIVE', false),
    'keepz_saved_cards' => env('KEEPZ_SAVED_CARDS_ENABLED', false),
    'web_origin' => rtrim((string) env('MILI_WEB_ORIGIN', env('APP_URL', 'https://mili.ge')), '/'),
];
