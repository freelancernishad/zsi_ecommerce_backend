<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Walmart Retail Product Import Configuration
    |--------------------------------------------------------------------------
    |
    | Default configuration for the independent Walmart product import module.
    | Tenant-specific settings in `site_settings` (group: `walmart`) override
    | these defaults at runtime.
    |
    */

    'provider' => env('WALMART_PROVIDER', 'walmart_io'), // walmart_io | walmart_marketplace | authorized_partner
    'environment' => env('WALMART_ENVIRONMENT', 'production'), // production | sandbox
    'api_enabled' => filter_var(env('WALMART_API_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'api_base_urls' => [
        'walmart_io' => [
            'production' => env('WALMART_IO_BASE_URL', 'https://developer.api.walmart.com/api-proxy/service/affil/product/v2'),
            'sandbox' => env('WALMART_IO_SANDBOX_BASE_URL', 'https://developer.api.walmart.com/api-proxy/service/affil/product/v2'),
        ],
        'walmart_marketplace' => [
            'production' => env('WALMART_MARKETPLACE_BASE_URL', 'https://marketplace.walmartapis.com'),
            'sandbox' => env('WALMART_MARKETPLACE_SANDBOX_BASE_URL', 'https://sandbox.walmartapis.com'),
        ],
        'authorized_partner' => [
            'production' => env('WALMART_PARTNER_BASE_URL', ''),
            'sandbox' => env('WALMART_PARTNER_SANDBOX_BASE_URL', ''),
        ],
    ],

    // Credential fallbacks (tenant site_settings take precedence and encrypt secrets)
    'client_id' => env('WALMART_CLIENT_ID', ''),
    'client_secret' => env('WALMART_CLIENT_SECRET', ''),
    'access_token' => env('WALMART_ACCESS_TOKEN', ''),
    'private_key' => env('WALMART_PRIVATE_KEY', ''),
    'key_version' => env('WALMART_KEY_VERSION', '1'),
    'api_key' => env('WALMART_API_KEY', ''),
    'service_name' => env('WALMART_SERVICE_NAME', 'Walmart Marketplace'),
    'publisher_id' => env('WALMART_PUBLISHER_ID', ''),
    'zip_code' => env('WALMART_ZIP_CODE', ''),
    'address' => env('WALMART_ADDRESS', ''),
    'store_id' => env('WALMART_STORE_ID', ''),
    'store_name' => env('WALMART_STORE_NAME', ''),

    // HTTP & Rate Limiting
    'timeout' => (int) env('WALMART_TIMEOUT', 20),
    'rate_limit_delay_ms' => (int) env('WALMART_RATE_LIMIT_DELAY_MS', 1200),
    'max_requests_per_minute' => (int) env('WALMART_MAX_REQUESTS_PER_MINUTE', 30),
    'retry_attempts' => (int) env('WALMART_RETRY_ATTEMPTS', 2),

    // Import Defaults
    'default_markup_type' => env('WALMART_DEFAULT_MARKUP_TYPE', 'percentage'), // percentage | fixed
    'default_profit_margin' => 0.0, // no markup unless the admin sets one in Settings
    'default_category_id' => env('WALMART_DEFAULT_CATEGORY_ID', null),
    'default_stock' => (int) env('WALMART_DEFAULT_STOCK', 0),
    'default_status' => env('WALMART_DEFAULT_STATUS', 'draft'), // draft | published
    'currency' => env('WALMART_CURRENCY', 'USD'),
    'image_mode' => env('WALMART_IMAGE_MODE', 'reference_url'), // reference_url | local_storage

    // Background & JIT Inventory Synchronization
    'auto_sync_enabled' => filter_var(env('WALMART_AUTO_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'sync_frequency_hours' => (int) env('WALMART_SYNC_FREQUENCY_HOURS', 6),
    'sync_batch_size' => (int) env('WALMART_SYNC_BATCH_SIZE', 50),
    'sync_on_product_view' => filter_var(env('WALMART_SYNC_ON_PRODUCT_VIEW', false), FILTER_VALIDATE_BOOLEAN),
    'sync_on_add_to_cart' => filter_var(env('WALMART_SYNC_ON_ADD_TO_CART', true), FILTER_VALIDATE_BOOLEAN),
    'sync_on_checkout' => filter_var(env('WALMART_SYNC_ON_CHECKOUT', true), FILTER_VALIDATE_BOOLEAN),

    // Security: Allowed retail Walmart hosts for URL identifier extraction
    'allowed_product_hosts' => [
        'walmart.com',
        'www.walmart.com',
    ],
];
