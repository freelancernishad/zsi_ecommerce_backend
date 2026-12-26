<?php

namespace App\Http\Middleware;

use App\Support\AuthCookie;
use App\Support\LoginToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticateUser
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // Check if the user is authenticated (supports both 'user' and 'api' JWT guards)
        $user = Auth::guard('user')->user() ?? Auth::guard('api')->user();
        if (!$user) {
            $response = response()->json([], 401);
            // Stale/expired/duplicate cookie: expire every variant
            // server-side so the browser stops replaying it at login.
            // Kept when the shop can still renew it (POST /auth/user/refresh).
            return $request->cookie('user_token') && !LoginToken::canRefresh($request->cookie('user_token'), 'user')
                ? AuthCookie::detachAll($response, 'user_token')
                : $response;
        }

        // Prevent cross-tenant JWT replay (reject tokens missing tenant_db or belonging to another tenant)
        if ($request->bearerToken()) {
            try {
                $tokenTenant = \Tymon\JWTAuth\Facades\JWTAuth::parseToken()->getPayload()->get('tenant_db');
                $currentDb = \App\Services\TenantDatabaseManager::currentDatabase();
                if (!$tokenTenant || ($currentDb && $tokenTenant !== $currentDb)) {
                    $response = response()->json(['message' => 'Unauthorized (tenant mismatch)'], 401);
                    return $request->cookie('user_token')
                        ? AuthCookie::detachAll($response, 'user_token')
                        : $response;
                }
            } catch (\Throwable $e) {
                $response = response()->json(['message' => 'Unauthorized'], 401);
                return $request->cookie('user_token')
                    ? AuthCookie::detachAll($response, 'user_token')
                    : $response;
            }
        }

        // Tokens issued before the last password change/reset are dead.
        if (!empty($user->password_changed_at)) {
            try {
                $raw = $request->bearerToken() ?? $request->cookie('user_token');
                $iat = $raw ? \Tymon\JWTAuth\Facades\JWTAuth::setToken($raw)->getPayload()->get('iat') : null;
                if ($iat && (int) $iat < \Illuminate\Support\Carbon::parse($user->password_changed_at)->timestamp) {
                    $response = response()->json(['message' => 'Session expired. Please log in again.'], 401);
                    return $request->cookie('user_token') ? AuthCookie::detachAll($response, 'user_token') : $response;
                }
            } catch (\Throwable $e) { /* payload already validated above */ }
        }

        if ($user->is_blocked) {
            return response()->json(['message' => 'Your account is blocked. Contact support.'], 403);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'Your account is not active.'], 403);
        }

        return $next($request);
    }
}
