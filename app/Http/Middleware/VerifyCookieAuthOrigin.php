<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * CSRF guard for cookie authentication.
 * Mutating requests authenticated via cookie must come from an allowed Origin.
 * Bearer-authenticated requests are unaffected.
 * "*" is never treated as a wildcard here: exact origin required.
 */
class VerifyCookieAuthOrigin
{
    public function handle(Request $request, Closure $next)
    {
        if (
            $request->attributes->get('auth_via_cookie')
            && in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            // Logout only clears the caller's own cookie; never trap it
            // behind the origin check.
            && !$request->is('api/auth/user/logout', 'api/auth/admin/logout')
        ) {
            $origin = $request->header('Origin');
            if ($origin) {
                $normalisedOrigin = self::normaliseOrigin($origin);
                $allowed = array_filter(array_map(
                    fn ($o) => is_string($o) ? self::normaliseOrigin($o) : null,
                    (array) config('cors.allowed_origins', [])
                ));
                $sameHost = $normalisedOrigin !== null
                    && parse_url($normalisedOrigin, PHP_URL_HOST) === $request->getHost()
                    && parse_url($normalisedOrigin, PHP_URL_SCHEME) === $request->getScheme()
                    && (parse_url($normalisedOrigin, PHP_URL_PORT)
                        ?? ($request->getScheme() === 'https' ? 443 : 80)) === $request->getPort();
                if (!$sameHost && ($normalisedOrigin === null || !in_array($normalisedOrigin, $allowed, true))) {
                    return response()->json(['message' => 'Origin not allowed.'], 403);
                }
            }
        }

        return $next($request);
    }

    /**
     * Normalise to "scheme://host[:port]" or return null when unusable (including "*").
     * Bare domains without a scheme (e.g. "admin.everythingpet.org") are normalised
     * using https:// (or http:// for localhost / 127.0.0.1).
     */
    public static function normaliseOrigin(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || $value === '*') {
            return null;
        }

        // If no scheme is present, treat bare hostname[:port] as https:// (http:// for local).
        if (!str_contains($value, '://')) {
            if (!preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?(?:\/.*)?$/', $value)) {
                return null;
            }
            $hostOnly = strtolower(explode(':', explode('/', $value)[0])[0]);
            $defaultScheme = in_array($hostOnly, ['localhost', '127.0.0.1'], true) ? 'http' : 'https';
            $value = $defaultScheme . '://' . $value;
        }

        $parts = parse_url($value);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        return $scheme . '://' . $host . ($port ? ':' . $port : '');
    }
}
