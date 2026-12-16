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

    'clerk' => [
        'secret_key' => env('CLERK_SECRET_KEY'),
        'frontend_api_url' => env('CLERK_FRONTEND_API_URL'),
        'api_url' => env('CLERK_API_URL', 'https://api.clerk.com/v1'),
        'authorized_parties' => array_values(array_filter(explode(',', (string) env('CLERK_AUTHORIZED_PARTIES', '')))),
        'webhook_secret' => env('CLERK_WEBHOOK_SECRET'),
        'timeout_seconds' => (int) env('CLERK_TIMEOUT_SECONDS', 10),
        'jwks_cache_seconds' => (int) env('CLERK_JWKS_CACHE_SECONDS', 3600),
        // The dashboard's inactivity limit (SRS 5.1).
        'dashboard_idle_minutes' => (int) env('CLERK_DASHBOARD_IDLE_MINUTES', 120),
        'staff_invitation_redirect_url' => env('CLERK_STAFF_INVITATION_REDIRECT_URL'),
    ],

    // Pages of the front end linked from emails; {order} and {receipt} are replaced.
    'storefront' => [
        'order_url' => env('STORE_ORDER_URL', 'http://localhost:3000/account/orders/{order}'),
        'receipt_review_url' => env('DASHBOARD_RECEIPT_URL', 'http://localhost:3001/receipts/{receipt}'),
    ],

    'stripe' => [
        // Used until the owner sets the keys in the dashboard settings.
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Storefront pages after the payment; {order} becomes the order number.
        'success_url' => env('STRIPE_SUCCESS_URL', 'http://localhost:3000/checkout/success?order={order}'),
        'cancel_url' => env('STRIPE_CANCEL_URL', 'http://localhost:3000/cart?order={order}'),
    ],

    'health' => [
        // Bearer token of the monitoring bot for GET /api/v1/health.
        'token' => env('HEALTH_TOKEN'),
    ],

    'geoip' => [
        // Header carrying the visitor's ISO country code, set by the CDN/proxy (Cloudflare: CF-IPCountry).
        'country_header' => env('GEOIP_COUNTRY_HEADER', 'CF-IPCountry'),
    ],

];
