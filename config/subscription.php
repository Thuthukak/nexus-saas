<?php

return [
    // Hours a requested plan change may wait for the processor's confirmation before the tenant may ask again.
    'pending_ttl_hours' => 72,

    // Names of the usage_counters.metric values for the two metered allowances (seats are counted live from users).
    // Set these to the values of your UsageMetric enum from overlay 3.
    'usage_metrics' => [
        'tickets' => env('SUBSCRIPTION_METRIC_TICKETS', 'support_tickets'),
        'volume' => env('SUBSCRIPTION_METRIC_VOLUME', 'payment_volume'),
    ],
];
