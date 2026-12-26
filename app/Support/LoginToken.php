<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Payload;
use Tymon\JWTAuth\Token;

/** Life of a login: valid for a short time, renewed while it is used, over after logout. */
class LoginToken
{
    /** Minutes one token is valid. */
    public static function minutes(string $guard): int
    {
        return $guard === 'admin'
            ? (int) config('auth_cookie.admin_token_minutes', 720)
            : (int) config('jwt.ttl');
    }

    /** Minutes after the real login until which it can be renewed. */
    private static function sessionMinutes(string $guard): int
    {
        return $guard === 'admin' ? AuthCookie::adminMinutes() : (int) config('jwt.refresh_ttl');
    }

    /** Reads a token that may be over but can still be renewed. Throws a JWTException otherwise. */
    public static function decodeForRefresh(string $token): Payload
    {
        $manager = JWTAuth::manager();
        try {
            $payload = $manager->setRefreshFlow()->decode(new Token($token));
        } finally {
            $manager->setRefreshFlow(false);
        }
        if ((int) $payload->get('iat') + self::sessionMinutes((string) $payload->get('guard')) * 60 < now()->timestamp) {
            throw new JWTException('The login is too old to be renewed.');
        }

        return $payload;
    }

    /** New token for the same login; the old one ends (after a few seconds, for calls already on their way). */
    public static function refresh(string $token, string $guard): string
    {
        $factory = JWTAuth::factory();
        $ttl = $factory->getTTL();
        $factory->setTTL(self::minutes($guard));
        try {
            return JWTAuth::setToken($token)->refresh();
        } finally {
            $factory->setTTL($ttl);
            JWTAuth::manager()->setRefreshFlow(false);
        }
    }

    /** Renews the login cookie once half of its time is over, so nobody is signed out while working. */
    public static function renewCookie(Request $request, JsonResponse $response, string $guard): JsonResponse
    {
        $token = $request->bearerToken();
        if (!$token || $request->attributes->get('auth_via_cookie') !== "{$guard}_token") {
            return $response;
        }

        try {
            $payload = self::decodeForRefresh($token);
            $left = (int) $payload->get('exp') - now()->timestamp;
            $full = self::minutes($guard) * 60;
            // $left > $full: a token from before the shorter times.
            if ($payload->get('impersonation') || ($left > $full / 2 && $left <= $full)) {
                return $response;
            }

            return AuthCookie::attachFresh(
                $response,
                "{$guard}_token",
                self::refresh($token, $guard),
                $guard === 'admin' ? AuthCookie::adminMinutes() : AuthCookie::userMinutes()
            );
        } catch (JWTException $e) {
            return $response; // still valid, only not renewable any more
        } catch (\Throwable $e) {
            Log::warning('Login could not be renewed: ' . $e->getMessage());

            return $response;
        }
    }

    /** True for a token that is over but can be exchanged at the refresh address. */
    public static function canRefresh(?string $token, string $guard): bool
    {
        if (!$token) {
            return false;
        }
        try {
            $payload = self::decodeForRefresh($token);

            return $payload->get('guard') === $guard && !$payload->get('impersonation') && (int) $payload->get('exp') <= now()->timestamp;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Ends a login for good. Throws when the ended login could not be saved. */
    public static function end(?string $token): void
    {
        $manager = JWTAuth::manager();
        // A token that is over could still be renewed, one that is too old to renew could still be valid.
        foreach ($token ? [true, false] : [] as $refreshFlow) {
            try {
                $manager->setRefreshFlow($refreshFlow)->invalidate(new Token($token), true);

                return;
            } catch (JWTException $e) {
                // Not usable in this way: nothing to end.
            } finally {
                $manager->setRefreshFlow(false);
            }
        }
    }
}
