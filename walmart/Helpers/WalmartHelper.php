<?php

namespace Walmart\Helpers;

use App\Services\TenantDatabaseManager;
use InvalidArgumentException;

class WalmartHelper
{
    /**
     * Extract a Walmart numeric item ID from a retail Walmart URL without performing any network request (SSRF-safe).
     */
    public static function extractItemIdFromUrl(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        $parsed = parse_url($trimmed);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            return null;
        }

        $scheme = strtolower($parsed['scheme']);
        if ($scheme !== 'https') {
            return null;
        }

        if (!empty($parsed['user']) || !empty($parsed['pass'])) {
            return null;
        }

        $host = strtolower($parsed['host']);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $allowedHosts = config('walmart.allowed_product_hosts', ['walmart.com', 'www.walmart.com']);
        if (!in_array($host, $allowedHosts, true)) {
            return null;
        }

        $path = (string) ($parsed['path'] ?? '');
        // Typical Walmart URLs:
        // https://www.walmart.com/ip/Product-Title-Here/123456789
        // https://www.walmart.com/ip/123456789
        if (preg_match('~/ip/(?:[^/]+/)?(\d{5,15})(?:[/?#]|$)~', $path, $m)) {
            return $m[1];
        }

        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $qs);
            foreach (['itemId', 'selectedSellerId', 'id'] as $key) {
                if ($key === 'itemId' && !empty($qs[$key]) && preg_match('/^\d{5,15}$/', (string) $qs[$key])) {
                    return (string) $qs[$key];
                }
            }
        }

        return null;
    }

    /**
     * Validate and normalize an incoming Walmart product identifier by type.
     */
    public static function validateIdentifier(string $value, string $type = 'auto'): array
    {
        $clean = trim($value);
        if ($clean === '') {
            throw new InvalidArgumentException('Product identifier cannot be empty.');
        }

        $normalizedType = strtolower(trim($type));

        if ($normalizedType === 'url' || ($normalizedType === 'auto' && preg_match('#^https?://#i', $clean))) {
            $itemId = self::extractItemIdFromUrl($clean);
            if ($itemId === null) {
                throw new InvalidArgumentException('Invalid or unsupported Walmart product URL. Only https://www.walmart.com/ip/... URLs are permitted.');
            }
            return ['type' => 'item_id', 'value' => $itemId, 'original_url' => $clean];
        }

        if ($normalizedType === 'upc' || ($normalizedType === 'auto' && preg_match('/^\d{12}$/', $clean))) {
            if (!preg_match('/^\d{12}$/', $clean)) {
                throw new InvalidArgumentException('UPC must be a 12-digit numeric code.');
            }
            return ['type' => 'upc', 'value' => $clean];
        }

        if ($normalizedType === 'gtin') {
            if (!preg_match('/^\d{8,14}$/', $clean)) {
                throw new InvalidArgumentException('GTIN must be an 8 to 14 digit numeric code.');
            }
            return ['type' => 'gtin', 'value' => $clean];
        }

        if ($normalizedType === 'ean') {
            if (!preg_match('/^\d{8,13}$/', $clean)) {
                throw new InvalidArgumentException('EAN must be an 8 to 13 digit numeric code.');
            }
            return ['type' => 'ean', 'value' => $clean];
        }

        if ($normalizedType === 'isbn') {
            $isbn = strtoupper(str_replace(['-', ' '], '', $clean));
            if (!preg_match('/^(?:\d{9}[\dX]|\d{13})$/', $isbn)) {
                throw new InvalidArgumentException('ISBN must be a valid 10 or 13 character code.');
            }
            return ['type' => 'isbn', 'value' => $isbn];
        }

        // Default / item_id
        if (!preg_match('/^[A-Za-z0-9_-]{3,40}$/', $clean)) {
            throw new InvalidArgumentException('Invalid Walmart item identifier format.');
        }

        return ['type' => $normalizedType === 'auto' ? 'item_id' : $normalizedType, 'value' => $clean];
    }

    /**
     * Validate an external API base URL against SSRF (HTTPS only, no private/loopback/link-local hosts).
     */
    public static function validateExternalApiBaseUrl(string $url): string
    {
        $trimmed = rtrim(trim($url), '/');
        if ($trimmed === '') {
            throw new InvalidArgumentException('API base URL cannot be empty.');
        }

        $parsed = parse_url($trimmed);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new InvalidArgumentException('Invalid API base URL.');
        }

        if (strtolower($parsed['scheme']) !== 'https') {
            throw new InvalidArgumentException('API base URL must use HTTPS.');
        }

        if (!empty($parsed['user']) || !empty($parsed['pass'])) {
            throw new InvalidArgumentException('API base URL must not contain embedded credentials.');
        }

        $host = strtolower($parsed['host']);
        $blockedHosts = ['localhost', '127.0.0.1', '::1', '0.0.0.0', 'metadata.google.internal', '169.254.169.254'];
        if (in_array($host, $blockedHosts, true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('API base URL points to a disallowed internal host.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new InvalidArgumentException('API base URL cannot point to a private or reserved IP address.');
            }
        }

        return $trimmed;
    }

    /**
     * Sanitize external HTML descriptions to remove active scripts, iframes, and inline JS handlers.
     */
    public static function sanitizeHtml(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $cleaned = preg_replace('#<(script|style|iframe|object|embed|form|meta|link)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $cleaned = preg_replace('#<(script|style|iframe|object|embed|form|meta|link)\b[^>]*/?>#is', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\son\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/javascript\s*:/i', '', $cleaned) ?? $cleaned;

        $allowed = '<p><br><ul><ol><li><b><strong><i><em><h2><h3><h4><span><div><table><thead><tbody><tr><th><td>';
        return trim(strip_tags($cleaned, $allowed));
    }

    /**
     * Sanitize plain text fields from external APIs.
     */
    public static function sanitizeText(?string $text, int $maxLength = 500): string
    {
        if ($text === null) {
            return '';
        }

        $plain = trim(preg_replace('/\s+/', ' ', strip_tags($text)) ?? '');
        if ($maxLength > 0 && mb_strlen($plain) > $maxLength) {
            return mb_substr($plain, 0, $maxLength);
        }

        return $plain;
    }

    /**
     * Mask a secret string for safe admin display.
     */
    public static function maskSecret(?string $value): ?string
    {
        $clean = trim((string) $value);
        if ($clean === '') {
            return null;
        }

        if (strlen($clean) <= 6) {
            return '••••••••';
        }

        return '••••••••' . substr($clean, -4);
    }

    /**
     * Recursively redact sensitive keys before writing log records.
     */
    public static function redactForLogs(array $context): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            $keyStr = strtolower((string) $key);
            if (preg_match('/(secret|token|private_key|api_key|password|signature|authorization)/', $keyStr)) {
                $redacted[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $redacted[$key] = self::redactForLogs($value);
            } else {
                $redacted[$key] = $value;
            }
        }
        return $redacted;
    }

    /**
     * Calculate retail price from supplier cost and markup rules. Returns null when cost is unavailable.
     */
    public static function calculateRetailPrice(?float $cost, string $markupType = 'percentage', float $markupValue = 0.0): ?float
    {
        if ($cost === null || $cost <= 0) {
            return null;
        }

        // The markup is used as given, also 0 or negative. New imports choose their own default.
        $retail = $markupType === 'fixed'
            ? ($cost + $markupValue)
            : ($cost * (1 + ($markupValue / 100)));
        return max(0.01, round($retail, 2));
    }

    /**
     * Return a stable tenant identifier for cache and lock isolation.
     */
    public static function tenantKey(): string
    {
        $db = TenantDatabaseManager::currentDatabase();
        return $db !== '' ? $db : ((string) config('database.connections.mysql.database', 'default') ?: 'default');
    }

    /**
     * Safely parse a positive numeric price from mixed upstream values.
     */
    public static function parsePositiveFloat(mixed $raw): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_array($raw)) {
            $raw = $raw['amount'] ?? $raw['value'] ?? $raw['price'] ?? null;
            if ($raw === null) {
                return null;
            }
        }

        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
            return $val > 0 ? round($val, 2) : null;
        }

        $clean = str_replace(',', '', trim((string) $raw));
        if (preg_match('/\d+(?:\.\d+)?/', $clean, $m)) {
            $val = (float) $m[0];
            return $val > 0 ? round($val, 2) : null;
        }

        return null;
    }
}
