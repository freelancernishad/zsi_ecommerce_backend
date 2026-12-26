<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook' => env('STRIPE_WEBHOOK_SECRET'),
        // Same .env values, never replaced by a store's saved settings.
        'env_secret' => env('STRIPE_SECRET'),
        'env_webhook' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'zsi_pay' => [
        // Used when the store has no own value in its payment settings.
        'base_url' => env('NEXT_PUBLIC_ZSI_PAY_BASE_URL', 'https://api-pay.zsi.ai/v1/payments'),
        'webhook_secret' => env('ZSI_PAY_WEBHOOK_SECRET'),
    ],

    'abstractapi' => [
        'email_validation_key' => env('ABSTRACTAPI_EMAIL_KEY'),
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
    ],

    'image_search' => [
        // AI requests per store and day; after that the picture search works without AI. 0 = never use AI.
        'ai_daily_limit' => (int) env('IMAGE_SEARCH_AI_DAILY_LIMIT', 500),
    ],

    'groq' => [
        'key' => env('GROQ_API_KEY'),
    ],

    'openrouter' => [
        'key' => env('OPENROUTER_API_KEY'),
    ],

    'cj' => [
        'api_key' => env('CJ_API_KEY'),
        'base_url' => env('CJ_BASE_URL', 'https://developers.cjdropshipping.com/api2.0/v1'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
        // Reserved for future server-to-server code exchange; not read yet.
        'team_id' => env('APPLE_TEAM_ID'),
        'key_id' => env('APPLE_KEY_ID'),
        'private_key_path' => env('APPLE_PRIVATE_KEY_PATH'),
    ],

    'revalidate' => [
        'secret' => env('REVALIDATE_SECRET'),
        'frontend_url' => env('FRONTEND_URL'),
    ],

];
