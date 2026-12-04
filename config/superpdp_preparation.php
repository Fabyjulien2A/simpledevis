<?php

$sandbox = env('APP_ENV') === 'sandbox'
    && env('APP_URL') === 'http://127.0.0.1:8000'
    && env('DB_CONNECTION') === 'superpdp_sandbox'
    && env('DB_DATABASE') === 'fabyjulien_simpledevis_test'
    && env('DB_USERNAME') === 'fabyjulien_simpledevis_test'
    && env('SUPERPDP_ENVIRONMENT') === 'sandbox'
    && env('SUPERPDP_API_URL') === 'https://api.superpdp.tech/v1.beta';
$client = $sandbox ? env('SUPERPDP_CII_SANDBOX_CLIENT_ID') : null;
$enabled = $sandbox && env('SUPERPDP_CII_WEB_ENABLED', false) === true
    && is_string($client) && $client !== '' && $client === env('SUPERPDP_CLIENT_ID');

return [
    'production_web_enabled' => env('SUPERPDP_CII_PRODUCTION_WEB_ENABLED', false) === true,
    'live_enabled' => $enabled,
    'web_enabled' => $enabled,
    'web_owner_authorization' => $sandbox,
    'sandbox_client_id' => is_string($client) && $client !== '' ? $client : null,
    // Kept for explicitly scoped legacy invocations. The owner POST does not set it.
    'authorization' => null,
];
