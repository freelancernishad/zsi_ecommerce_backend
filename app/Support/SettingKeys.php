<?php

namespace App\Support;

use App\Models\Product;

/** The only settings that can be saved from the admin panel. Add a new one here first. */
class SettingKeys
{
    /** site_settings, by group. Walmart, Alibaba, sync, sitemap and robots have their own checked addresses. */
    private const SITE = [
        'general' => [
            'store_name', 'store_tagline', 'store_description', 'store_url', 'store_address', 'store_logo',
            'store_country', 'store_state', 'store_city', 'store_postal_code',
            'site_name', 'site_title', 'site_description', 'site_logo', 'site_favicon', 'site_url', 'admin_url',
            'site_email', 'site_phone', 'site_address', 'site_jurisdiction', 'support_email', 'support_phone',
            'primary_color', 'accent_color', 'header_bg_color', 'header_text_color', 'footer_bg_color', 'footer_text_color',
            'timezone', 'currency', 'currency_symbol', 'currency_position', 'date_format', 'time_format',
            'maintenance_mode', 'guest_checkout', 'order_prefix', 'copyright_text', 'privacy_policy_link', 'terms_service_link',
            'facebook_link', 'instagram_link', 'twitter_link', 'youtube_link', 'facebook_url', 'instagram_url',
        ],
        'announcement' => ['store_notice', 'store_notice_enabled'],
        'homepage' => [
            'home_hero', 'home_spring_fling', 'home_trends', 'home_trends_title', 'home_viral_pick_id',
            'home_carousel_categories', 'home_brand_section', 'home_brands', 'site_navigation',
        ],
        'footer' => ['home_pre_footer', 'site_footer'],
        'font_family' => ['heading_font', 'body_font', 'base_font_size', 'custom_font_name', 'custom_font_file_url', 'custom_font_file_name'],
        'seo' => [
            'meta_title', 'meta_description', 'meta_keywords', 'canonical_url', 'og_image', 'og_site_name', 'og_description',
            'twitter_handle', 'google_analytics_id', 'google_tag_manager_id', 'google_site_verification', 'facebook_pixel_id',
            'robots_indexing', 'sitemap_enabled',
        ],
        'schema' => ['schema_settings', 'schema_toggles', 'schema_auto_sync_profile', 'schema_page_overrides', 'schema_product_overrides'],
        'chat' => [
            'chat_enabled', 'chat_mobile_enabled', 'chat_provider', 'chat_sync_user', 'chat_visibility',
            'crisp_website_id', 'tawk_property_id', 'tawk_widget_id', 'tawk_direct_chat_link',
        ],
        'payments' => [
            'cod_enabled', 'cod_instructions', 'cod_extra_fee',
            'stripe_enabled', 'stripe_mode', 'stripe_publishable_key', 'stripe_secret_key', 'stripe_webhook_secret',
            'stripe_card_enabled', 'stripe_checkout_session_enabled', 'stripe_apple_pay_enabled', 'stripe_google_pay_enabled',
            'stripe_link_enabled', 'stripe_bank_enabled', 'stripe_amazon_pay_enabled',
            'zsi_pay_enabled', 'zsi_pay_mode', 'zsi_pay_sandbox', 'zsi_pay_base_url', 'zsi_pay_project_id',
            'zsi_pay_api_key', 'zsi_pay_api_secret', 'zsi_pay_webhook_secret',
        ],
        'email' => [
            'mail_mailer', 'mail_host', 'mail_port', 'mail_username', 'mail_password', 'mail_encryption',
            'mail_from_address', 'mail_from_name',
        ],
        'ai' => [
            'gemini_api_key', 'gemini_api_keys_list', 'groq_enabled', 'groq_api_key', 'openrouter_enabled', 'openrouter_api_key',
        ],
        'aws' => ['aws_access_key_id', 'aws_secret_access_key', 'aws_default_region', 'aws_bucket', 'aws_url', 'aws_endpoint'],
        'google' => ['google_auth_enabled', 'google_client_id', 'google_client_secret', 'google_login_flow', 'google_redirect_uri'],
        'apple' => [
            'apple_auth_enabled', 'apple_client_id', 'apple_team_id', 'apple_key_id', 'apple_private_key',
            'apple_login_flow', 'apple_redirect_uri',
        ],
        'cjdropshipping' => [
            'cj_api_key', 'cj_base_url', 'cj_auto_sync', 'cj_default_profit_margin', 'cj_default_shipping_country',
            'cj_sync_on_product_view', 'cj_sync_on_add_to_cart', 'cj_sync_on_checkout',
        ],
        'amazon' => [
            'amazon_affiliate_tag', 'amazon_auto_sync', 'amazon_brightdata_api_key', 'amazon_brightdata_zone',
            'amazon_scraper_provider', 'amazon_default_profit_margin', 'amazon_default_status', 'amazon_default_stock',
            'amazon_sync_on_product_view', 'amazon_sync_on_add_to_cart', 'amazon_sync_on_checkout',
        ],
        'aliexpress' => [
            'aliexpress_api_key', 'aliexpress_app_key', 'aliexpress_app_secret', 'aliexpress_access_token', 'aliexpress_refresh_token',
            'aliexpress_rapidapi_key', 'aliexpress_rapidapi_host', 'aliexpress_scraper_provider', 'aliexpress_callback_url',
            'aliexpress_currency', 'aliexpress_ship_to_country', 'aliexpress_auto_sync', 'aliexpress_default_profit_margin',
            'aliexpress_default_stock', 'aliexpress_sync_on_product_view', 'aliexpress_sync_on_add_to_cart', 'aliexpress_sync_on_checkout',
        ],
        'policies' => [
            'privacy_policy_enabled', 'privacy_policy_title', 'privacy_policy_url', 'privacy_policy_content',
            'terms_service_enabled', 'terms_service_title', 'terms_service_url', 'terms_service_content',
            'refund_policy_enabled', 'refund_policy_title', 'refund_policy_url', 'refund_policy_content',
            'shipping_policy_enabled', 'shipping_policy_title', 'shipping_policy_url', 'shipping_policy_content',
            'cancellation_policy_enabled', 'cancellation_policy_title', 'cancellation_policy_url', 'cancellation_policy_content',
        ],
    ];

    /**
     * system_settings that are copied into the running configuration.
     * No name may contain a dot: app, database, auth, jwt, session and store choice stay out of reach.
     */
    private const SYSTEM_CONFIG = [
        'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_ENCRYPTION', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME',
        'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION', 'AWS_BUCKET', 'AWS_FILE_LOAD_BASE', 'AWS_USE_PATH_STYLE_ENDPOINT',
        'STRIPE_KEY', 'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET',
        'TWILIO_SID', 'TWILIO_AUTH_TOKEN', 'TWILIO_PHONE_NUMBER',
    ];

    /** system_settings that are only read from the table. */
    private const SYSTEM_OTHER = [
        'ADMIN_EMAIL', 'ADMIN_URL', 'admin_url', 'STORE_URL', 'store_url', 'FRONTEND_URL', 'maintenance_mode',
        'app_name', 'app_logo', 'site_name', 'site_description', 'site_logo', 'site_favicon', 'store_name', 'store_tagline',
        'primary_color', 'support_email', 'gemini_api_key',
        'google_auth_enabled', 'google_client_id', 'google_client_secret', 'google_login_flow',
        'apple_auth_enabled', 'apple_client_id', 'apple_login_flow', 'apple_redirect_uri',
    ];

    /** @return string[] */
    public static function forSiteGroup(string $group): array
    {
        if ($group === 'tax_sources') {
            return array_map(fn ($source) => 'tax_source_' . $source, Product::TAX_SOURCES);
        }

        return self::SITE[$group] ?? [];
    }

    public static function isSystemKey(string $key): bool
    {
        return self::mayChangeConfig($key) || in_array($key, self::SYSTEM_OTHER, true);
    }

    public static function mayChangeConfig(string $key): bool
    {
        return in_array($key, self::SYSTEM_CONFIG, true);
    }
}
