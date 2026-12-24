<?php
namespace App\Support;
use Illuminate\Http\Request;
class SafeUrl {
    /** Allow only http(s) URLs on this store's own hosts (frontend_url, tenant root, www variant). */
    public static function isAllowed(?string $url, ?Request $request = null): bool {
        if (!is_string($url) || trim($url) === '') return false;
        $url = trim($url);
        // Relative path: single slash, no backslash/tab tricks.
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//') && !str_contains($url, '\\') && !preg_match('/[\x00-\x20]/', $url)
                && !preg_match('/%(09|0a|0d|5c)/i', $url); // encoded tab/newline/backslash -> //evil in some browsers
        }
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) || empty($parts['host'])) return false;
        if (!empty($parts['user']) || !empty($parts['pass'])) return false;
        $host = strtolower($parts['host']);
        $allowed = [];
        $frontendHost = parse_url((string) config('app.frontend_url'), PHP_URL_HOST);
        if ($frontendHost) $allowed[] = strtolower($frontendHost);
        if ($request) {
            $reqHost = strtolower($request->getHost());
            $root = preg_replace('/^(api|admin)\./', '', $reqHost);
            $allowed[] = $reqHost; $allowed[] = $root; $allowed[] = 'www.' . $root;
            // X-Tenant-Domain / Origin are client-controlled: trust them only
            // when they name a configured tenant domain.
            $configured = array_map(fn ($d) => strtolower(preg_replace('/:\d+$/', '', (string) $d)), array_keys((array) config('tenants.domains', [])));
            foreach ($configured as $d) {
                $rootD = preg_replace('/^(api|admin)\./', '', $d);
                $allowed[] = $d; $allowed[] = $rootD; $allowed[] = 'www.' . preg_replace('/^www\./', '', $rootD);
            }
        }
        return in_array($host, array_unique($allowed), true);
    }
    public static function orFallback(?string $url, string $fallback, ?Request $request = null): string {
        return self::isAllowed($url, $request) ? trim((string) $url) : $fallback;
    }
    /** Fixed in-app path from any client-supplied verify/redirect value. */
    public static function safePath(?string $value, string $fallback = '/verify-email'): string {
        if (!is_string($value) || trim($value) === '') return $fallback;
        $value = trim($value);
        $path = parse_url($value, PHP_URL_PATH);
        if (!is_string($path) || !preg_match('#^/[A-Za-z0-9/_\-]*$#', $path) || str_starts_with($path, '//')) return $fallback;
        return $path;
    }
}
