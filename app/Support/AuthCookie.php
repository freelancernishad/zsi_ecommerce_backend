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

    public static function userMinutes(): int
    {
        return (int) config('auth_cookie.user_minutes', 43200);
    }

    public static function adminMinutes(): int
    {
        return (int) config('auth_cookie.admin_minutes', 10080);
    }
}
