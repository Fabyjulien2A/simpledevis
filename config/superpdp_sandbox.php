<?php

return [
    'oauth_auto_refresh_enabled' => env('SUPERPDP_SANDBOX_OAUTH_AUTO_REFRESH_ENABLED', false) === true,
    'outgoing_status_read_enabled' => env('SUPERPDP_SANDBOX_OUTGOING_STATUS_READ_ENABLED', false) === true,
    'outgoing_status_oauth_auto_refresh_enabled' => env('SUPERPDP_SANDBOX_OUTGOING_STATUS_OAUTH_AUTO_REFRESH_ENABLED', false) === true,
    'outgoing_status_auto_sync_enabled' => env('SUPERPDP_SANDBOX_OUTGOING_STATUS_AUTO_SYNC_ENABLED', false) === true,
    'outgoing_status_pilot_enabled' => env('SUPERPDP_SANDBOX_OUTGOING_STATUS_PILOT_ENABLED', false),
    'outgoing_status_pilot_invoice_id' => env('SUPERPDP_SANDBOX_OUTGOING_STATUS_PILOT_INVOICE_ID'),
    'outgoing_status_auto_sync' => [
        'invoices' => max(1, min(50, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_BATCH_SIZE', 5))),
        'pages' => max(1, min(10, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_PAGE_LIMIT', 3))),
        'page_size' => max(1, min(100, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_PAGE_SIZE', 100))),
        'seconds' => max(70, min(600, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_BUDGET_SECONDS', 180))),
        'old_days' => max(1, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_OLD_DAYS', 7)),
        'recent_minutes' => max(1, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_RECENT_MINUTES', 15)),
        'stable_minutes' => max(1, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_STABLE_MINUTES', 180)),
        'collected_minutes' => max(1, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_COLLECTED_MINUTES', 1440)),
        'retry_minutes' => max(1, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_RETRY_MINUTES', 15)),
        'retry_max_minutes' => max(1, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_RETRY_MAX_MINUTES', 180)),
        'quota_minutes' => max(1, (int) env('SUPERPDP_SANDBOX_OUTGOING_STATUS_QUOTA_MINUTES', 15)),
    ],

    // Independent opt-in: never reuse reception tokens or their persistence/refresh flow.
    'conversion_enabled' => env('SUPERPDP_SANDBOX_CONVERSION_ENABLED', false),
];
