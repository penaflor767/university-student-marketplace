<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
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

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'ca_bundle' => env('TURNSTILE_CA_BUNDLE'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL').'/api/auth/google/callback'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
        'allowed_email_domains' => array_values(array_filter(array_map(
            static fn (string $domain): string => strtolower(trim($domain)),
            explode(',', (string) env('GOOGLE_ALLOWED_EMAIL_DOMAINS', 'carsu.edu.ph'))
        ))),
        'guzzle' => [
            'verify' => env('GOOGLE_CA_BUNDLE') ?: true,
            'connect_timeout' => 5,
            'timeout' => 15,
        ],
    ],

    'xendit' => [
        'secret_key' => env('XENDIT_SECRET_KEY'),
        'callback_token' => env('XENDIT_CALLBACK_TOKEN'),
        'api_url' => env('XENDIT_API_URL', 'https://api.xendit.co'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
        'country' => env('XENDIT_COUNTRY', 'PH'),
        'currency' => env('XENDIT_CURRENCY', 'PHP'),
    ],

    'marketplace' => [
        'checkout_mode' => env('MARKETPLACE_CHECKOUT_MODE', 'demo'),
        'demo_payment_methods' => [
            'gcash' => 'GCash',
            'maya' => 'Maya',
            'cash_on_pickup' => 'Cash on campus meetup',
        ],
    ],

];
