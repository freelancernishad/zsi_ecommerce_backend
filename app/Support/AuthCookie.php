<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Cookie;

class AuthCookie
{
    /**
     * Cookie domain for the current request host.
     *
     * Multi-tenant: each store's api.* subdomain maps to its own parent
     * domain (config/tenants.php "cookie_domains"). The legacy global
     * AUTH_COOKIE_DOMAIN is honoured only when it suffix-matches the
     * request host (or on localhost dev), because a browser silently
     * rejects a cookie whose Domain does not match the response host.
     * Unknown hosts get a host-only cookie instead of an invalid one.
     */
    public static function resolveDomain(): ?string
    {
        $host = strtolower((string) request()->getHost());

        $map = (array) config('tenants.cookie_domains', []);
        if (isset($map[$host])) {
            return $map[$host];
        }

        $configured = config('auth_cookie.domain');
        if (is_string($configured) && $configured !== '') {
            $suffix = ltrim(strtolower($configured), '.');
            if (
                $host === $suffix ||
                str_ends_with($host, '.' . $suffix) ||
                in_array($host, ['localhost', '127.0.0.1'], true)
            ) {
                return $configured;
            }
        }

        return null;
    }

    public static function make(string $name, string $token, int $minutes): Cookie
    {
        return cookie(
            $name,
            $token,
            $minutes,
            '/',
            self::resolveDomain(),
            config('auth_cookie.secure'),
            true,   // httpOnly — JavaScript cannot read it
            false,  // raw
            config('auth_cookie.same_site')
        );
    }

    public static function forget(string $name): Cookie
    {
        return cookie(
            $name,
            '',
            -1,
            '/',
            self::resolveDomain(),
            config('auth_cookie.secure'),
            true,
            false,
            config('auth_cookie.same_site')
        );
    }

    public static function attach(JsonResponse $response, string $name, string $token, int $minutes): JsonResponse
    {
        return $response->withCookie(self::make($name, $token, $minutes));
    }

    public static function detach(JsonResponse $response, string $name): JsonResponse
    {
        return $response->withCookie(self::forget($name));
    }

    /**
     * Expire every variant of the cookie (host-only, resolved tenant domain,
     * and legacy configured domain). Browsers keep multiple variants when
     * the cookie domain setting changed between deploys, and a stale
     * duplicate can trap users in a login redirect loop.
     */
    public static function detachAll(JsonResponse $response, string $name): JsonResponse
    {
        $domains = [null, self::resolveDomain(), config('auth_cookie.domain')];
        foreach (array_unique($domains, SORT_REGULAR) as $domain) {
            $response->withCookie(cookie(
                $name, '', -1, '/', $domain,
                config('auth_cookie.secure'), true, false,
                config('auth_cookie.same_site')
            ));
        }
        return $response;
    }

    /**
     * Issue a fresh cookie after expiring stale variants, so a duplicate
     * cookie from an older deploy cannot shadow the new session.
     * Order matters: expire first, then attach (same name+domain+path
     * overwrites the expire header for that variant).
     */
    public static function attachFresh(JsonResponse $response, string $name, string $token, int $minutes): JsonResponse
    {
        return self::attach(self::detachAll($response, $name), $name, $token, $minutes);
    }

    public static function userMinutes(): int
    {
        return (int) config('auth_cookie.user_minutes', 43200);
    }

    public static function adminMinutes(): int
    {
        return (int) config('auth_cookie.admin_minutes', 10080);
    }
}
