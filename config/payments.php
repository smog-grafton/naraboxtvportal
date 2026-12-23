<?php

return [
    'iotec' => [
        // User-facing retry windows. A stale attempt remains open with ioTec and is
        // reconciled; it simply stops blocking a new attempt in the product UI.
        'mobile_money_stale_minutes' => (int) env('IOTEC_MOBILE_MONEY_STALE_MINUTES', 5),
        'card_stale_minutes' => (int) env('IOTEC_CARD_STALE_MINUTES', 20),

        // The first status check is delayed briefly so ioTec can create the collection.
        'reconciliation_delays_seconds' => array_values(array_map(
            'intval',
            explode(',', (string) env(
                'IOTEC_RECONCILIATION_DELAYS_SECONDS',
                '10,20,40,60,90,120,180,300,600,1800,3600,10800,21600,86400'
            ))
        )),
        'max_reconciliation_attempts' => (int) env('IOTEC_MAX_RECONCILIATION_ATTEMPTS', 30),
    ],
];
