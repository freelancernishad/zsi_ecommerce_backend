<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Alibaba.com Dropshipping & Open Platform Configuration
    |--------------------------------------------------------------------------
    |
    | Default configuration for the Alibaba.com Open Platform module.
    | Tenant-specific settings in `site_settings` (group: `alibaba`) override
    | these defaults at runtime.
    |
    */

    'provider_mode' => env('ALIBABA_PROVIDER_MODE', 'official'), // official | rapidapi | auto
    'environment' => env('ALIBABA_ENVIRONMENT', 'production'), // production | sandbox
    'api_enabled' => filter_var(env('ALIBABA_API_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Official Alibaba.com Open Platform endpoints (ISV-Dropshipping / IOP)
    'oauth_authorize_url' => env('ALIBABA_OAUTH_AUTHORIZE_URL', 'https://openapi-auth.alibaba.com/oauth/authorize'),
    'oauth_token_url' => env('ALIBABA_OAUTH_TOKEN_URL', 'https://openapi-api.alibaba.com/rest/auth/token/create'),
    'oauth_refresh_url' => env('ALIBABA_OAUTH_REFRESH_URL', 'https://openapi-api.alibaba.com/rest/auth/token/refresh'),
    'gateway_url' => env('ALIBABA_GATEWAY_URL', 'https://openapi-api.alibaba.com/sync'),
    'rest_url' => env('ALIBABA_REST_URL', 'https://openapi-api.alibaba.com/rest'),

    // Official credentials (tenant site_settings take precedence and encrypt secrets)
    'app_key' => env('ALIBABA_APP_KEY', ''),
    'app_secret' => env('ALIBABA_APP_SECRET', ''),
    'access_token' => env('ALIBABA_ACCESS_TOKEN', ''),
    'refresh_token' => env('ALIBABA_REFRESH_TOKEN', ''),
    'callback_url' => env('ALIBABA_CALLBACK_URL', ''),

    // Optional RapidAPI fallback
    'rapidapi_key' => env('ALIBABA_RAPIDAPI_KEY', ''),
    'rapidapi_host' => env('ALIBABA_RAPIDAPI_HOST', 'alibaba-datahub.p.rapidapi.com'),

    // HTTP & Rate Limiting
    'timeout' => (int) env('ALIBABA_TIMEOUT', 25),
    'rate_limit_delay_ms' => (int) env('ALIBABA_RATE_LIMIT_DELAY_MS', 1000),

    // Import Defaults
    'default_profit_margin' => 0.0, // no markup unless the admin sets one in Settings
    'default_stock' => (int) env('ALIBABA_DEFAULT_STOCK', 50),
    'default_status' => env('ALIBABA_DEFAULT_STATUS', 'draft'), // draft | published
    'max_moq' => (int) env('ALIBABA_MAX_MOQ', 5),
    'currency' => env('ALIBABA_CURRENCY', 'USD'),
    'ship_to_country' => env('ALIBABA_SHIP_TO_COUNTRY', 'US'),
    'ship_to_address' => env('ALIBABA_SHIP_TO_ADDRESS', '74-09 37TH Avenue, Suite 203B, Jackson Heights, NY 11372'),
    'ship_to_city' => env('ALIBABA_SHIP_TO_CITY', 'Jackson Heights'),
    'ship_to_state' => env('ALIBABA_SHIP_TO_STATE', 'NY'),
    'ship_to_zip' => env('ALIBABA_SHIP_TO_ZIP', '11372'),
    'language' => env('ALIBABA_LANGUAGE', 'en'),

    // Sync Settings
    'auto_sync' => filter_var(env('ALIBABA_AUTO_SYNC', true), FILTER_VALIDATE_BOOLEAN),
];
