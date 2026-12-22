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
        $response->withCookie(cookie(
            $name, '', -1, '/', null,
            config('auth_cookie.secure'), true, false,
            config('auth_cookie.same_site')
        ));
        $domain = config('auth_cookie.domain');
        if ($domain) {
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
