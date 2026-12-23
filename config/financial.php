<?php

return [
    // Gateway credential checks. Paystack's balance endpoint answers 200 only for a valid secret key.
    // Paysharp's test endpoint is NOT known to this build: set FINANCIAL_PAYSHARP_TEST_URL, otherwise
    // Paysharp credentials fail closed (cannot be enabled).
    'gateways' => [
        'paystack' => ['test_url' => env('FINANCIAL_PAYSTACK_TEST_URL', 'https://api.paystack.co/balance')],
        'paysharp' => ['test_url' => env('FINANCIAL_PAYSHARP_TEST_URL')],
    ],
    'gateway_timeout_seconds' => 10,

    // How long the PDF link in an invoice email stays valid.
    'invoice_link_days' => (int) env('FINANCIAL_INVOICE_LINK_DAYS', 30),
];
