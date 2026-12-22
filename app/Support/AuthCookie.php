<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Cookie;

class AuthCookie
{
    public static function make(string $name, string $token, int $minutes): Cookie
    {
        return cookie(
            $name,
            $token,
            $minutes,
            '/',
            config('auth_cookie.domain'),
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
            config('auth_cookie.domain'),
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
     * Expire every variant of the cookie (host-only AND configured-domain).
     * Browsers keep both when the cookie domain setting changed between
     * deploys, and the stale duplicate is what traps users in a login
     * redirect loop. Clearing only one variant does not break the loop.
     */
    public static function detachAll(JsonResponse $response, string $name): JsonResponse
    {
        $domains = [null, config('auth_cookie.domain')];

        // Legacy cleanup: earlier deploys scoped the cookie to the API
        // host's parent domain. Expire that variant too so a stale
        // duplicate cannot shadow the new host-only session. Only
        // suffix-matching domains can be expired from this host.
        $host = strtolower((string) request()->getHost());
        foreach (['.goldenmarkstore.com'] as $legacy) {
            if (str_ends_with($host, $legacy)) {
                $domains[] = $legacy;
            }
        }

        foreach (array_unique($domains, SORT_REGULAR) as $domain) {
            if ($domain === '') {
                continue;
            }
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
