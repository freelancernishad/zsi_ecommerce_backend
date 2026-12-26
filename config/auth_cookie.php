<?php

return [
    // Shared parent domain for subdomain setups, e.g. ".example.com".
    // Leave empty for a host-only cookie on the API host.
    'domain' => env('AUTH_COOKIE_DOMAIN') ?: null,

    // Must be true in production (HTTPS). Only set false for local http dev.
    'secure' => filter_var(env('AUTH_COOKIE_SECURE', true), FILTER_VALIDATE_BOOLEAN),

    // "lax" when storefront/admin/api share a parent domain.
    // "none" (requires secure=true) when the API is on a different site.
    'same_site' => env('AUTH_COOKIE_SAME_SITE', 'lax'),

    // Cookie lifetimes in minutes. Defaults preserve today's behaviour:
    // customer 30 days (matches JWT_REFRESH_TTL), admin 7 days. After that a new login is needed.
    'user_minutes' => (int) env('AUTH_COOKIE_USER_MINUTES', 43200),
    'admin_minutes' => (int) env('AUTH_COOKIE_ADMIN_MINUTES', 10080),

    // How long an admin login works without using the panel. It is renewed while the panel is used.
    'admin_token_minutes' => (int) env('JWT_ADMIN_TTL', 720),

    // Admin impersonation (one-time code exchange into HttpOnly cookie).
    'impersonation_enabled' => filter_var(env('IMPERSONATION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'impersonation_code_seconds' => (int) env('IMPERSONATION_CODE_SECONDS', 120),
    'impersonation_minutes' => (int) env('IMPERSONATION_SESSION_MINUTES', 60),
];
