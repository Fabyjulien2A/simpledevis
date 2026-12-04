<?php

use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Stripe
    |--------------------------------------------------------------------------
    */

    'stripe' => [
        'model' => User::class,
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'pro_price_id' => env('STRIPE_PRICE_PRO'),

        'webhook' => [
            'secret' => env('STRIPE_WEBHOOK_SECRET'),
            'tolerance' => env('STRIPE_WEBHOOK_TOLERANCE', 300),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SUPER PDP
    |--------------------------------------------------------------------------
    */

    'superpdp' => [
        'environment' => env('SUPERPDP_ENVIRONMENT'),
        'reception_schedule_enabled' => env('SUPERPDP_RECEPTION_SCHEDULE_ENABLED', false) === true,
        'reception_schedule_max_pages' => (int) env('SUPERPDP_RECEPTION_SCHEDULE_MAX_PAGES', 1),
        // Opt-in binding to the local Burger Queen company ID; never active in production.
        'sandbox_identity' => [
            'company_id' => env('SUPERPDP_SANDBOX_COMPANY_ID'),
            'number_scheme' => env('SUPERPDP_SANDBOX_COMPANY_NUMBER_SCHEME'),
            'number' => env('SUPERPDP_SANDBOX_COMPANY_NUMBER'),
        ],
        // Origine seule : les requêtes SDK d'annuaire ajoutent /v1.beta.
        'directory_base_url' => env('SUPERPDP_DIRECTORY_BASE_URL', 'https://api.superpdp.tech'),
        'client_id' => env('SUPERPDP_CLIENT_ID'),
        'client_secret' => env('SUPERPDP_CLIENT_SECRET'),

        'redirect_uri' => env(
            'SUPERPDP_REDIRECT_URI',
            'http://127.0.0.1:8000/facturation-electronique/callback'
        ),

        'authorize_url' => env(
            'SUPERPDP_AUTHORIZE_URL',
            'https://api.superpdp.tech/oauth2/authorize'
        ),

        'token_url' => env(
            'SUPERPDP_TOKEN_URL',
            'https://api.superpdp.tech/oauth2/token'
        ),

        'revoke_url' => env(
            'SUPERPDP_REVOKE_URL',
            'https://api.superpdp.tech/oauth2/revoke'
        ),

        'api_url' => env(
            'SUPERPDP_API_URL',
            'https://api.superpdp.tech/v1.beta'
        ),
    ],

];
