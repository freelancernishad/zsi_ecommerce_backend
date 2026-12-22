<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Attach the HttpOnly auth cookie as a Bearer token, but only on paths that
 * actually need authentication (or optional authentication).
 *
 * Deny-by-default: public/guest routes (catalog, webhooks, guest checkout
 * gateways, login/register/password-reset, ...) never get a token attached.
 * An explicit Bearer header always wins and is never overwritten.
 */
class AttachJwtFromCookie
{
    /** Public auth endpoints: never attach a (possibly stale) cookie. */
    private const EXCLUDED = [
        'api/auth/user/login',
        'api/auth/user/login/*',
        'api/auth/user/register',
        'api/auth/user/impersonate/exchange',
        'api/auth/admin/login',
        'api/user/password/*',
        'api/admin/password/*',
        'api/admin/verify-otp',
        'api/admin/resend/*',
        'api/admin/email/verify/*',
        'api/verify-otp',
        'api/resend/*',
        'api/email/verify/*',
    ];

    /** Paths that authenticate with the admin cookie. Checked first. */
    private const ADMIN_PATHS = [
        'api/admin/*',
        'api/v1/admin/*',
        'api/auth/admin/*',
        'api/twilio/send-sms',
        'admin/*',
        'quick-payments/invoice/*',
        'api/quick-payments/invoice/*',
        'db-check',
        'run-migrate',
        'clear-cache',
        'payment/test-intent',
    ];

    /** Paths that authenticate (or optionally authenticate) with the user cookie. */
    private const USER_PATHS = [
        'api/user/*',
        'api/auth/user/*',
        'api/ecommerce/reviews',
        'api/ecommerce/my-reviews',
        'api/ecommerce/pending-reviews',
        'api/payment/stripe/subscribe',
        'api/payment/stripe/cancel-subscription',
        'api/payment/stripe/update-payment-intent',
        'api/payment/stripe/save-card',
        'api/payment/stripe/cards',
        'api/payment/stripe/cards/*',
        'api/payment/stripe/verify-card/*',
        'api/payment/stripe/payment-details/*',
        'api/payment/stripe/checkout',
        'api/payment/stripe/payment-intent',
        'api/payment/zsipay/checkout',
        'api/payment/zsipay/verify/*',
        'api/ecommerce/recommendations/for-you',
        'api/ecommerce/track',
        'user/*',
    ];

    /** Refresh endpoints legitimately receive an expired token cookie. */
    private const REFRESH_PATHS = [
        'api/auth/user/refresh',
        'api/auth/admin/refresh',
    ];

    public function handle(Request $request, Closure $next)
    {
        if (!$request->bearerToken()) {
            $path = trim($request->path(), '/');

            if (!$this->matchesAny($path, self::EXCLUDED)) {
                $cookieName = null;
                if ($this->matchesAny($path, self::ADMIN_PATHS)) {
                    $cookieName = 'admin_token';
                } elseif ($this->matchesAny($path, self::USER_PATHS)) {
                    $cookieName = 'user_token';
                }

                if ($cookieName) {
                    $token = $request->cookie($cookieName) ?? $_COOKIE[$cookieName] ?? null;
                    if (
                        is_string($token)
                        && $token !== ''
                        && (in_array($path, self::REFRESH_PATHS, true) || !$this->isExpiredOrMalformed($token))
                    ) {
                        $request->headers->set('Authorization', 'Bearer ' . $token);
                        $request->attributes->set('auth_via_cookie', $cookieName);
                    }
                }
            }
        }

        return $next($request);
    }

    private function matchesAny(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === $path) {
                return true;
            }
            if (str_ends_with($pattern, '/*')) {
                $prefix = substr($pattern, 0, -2);
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * True when the JWT payload is unreadable or its exp is in the past.
     * Payload is NOT trusted for auth (the guard verifies the signature);
     * this only keeps stale cookies out of guest/public flows.
     */
    private function isExpiredOrMalformed(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return true;
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($payload === false) {
            return true;
        }

        $claims = json_decode($payload, true);
        if (!is_array($claims) || !isset($claims['exp']) || !is_numeric($claims['exp'])) {
            return true;
        }

        return (int) $claims['exp'] <= time();
    }
}
