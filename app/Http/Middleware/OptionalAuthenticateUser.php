<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
class OptionalAuthenticateUser {
    /** Guest-allowed endpoints that optionally use the logged-in user.
        No token = guest. A presented token must be valid AND issued for this tenant. */
    public function handle(Request $request, Closure $next) {
        if (!$request->bearerToken()) return $next($request);
        try {
            $payload = \Tymon\JWTAuth\Facades\JWTAuth::parseToken()->getPayload();
            $tokenTenant = $payload->get('tenant_db');
            $guard = $payload->get('guard');
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $currentDb = \App\Services\TenantDatabaseManager::currentDatabase();
        if (!$tokenTenant || ($currentDb && $tokenTenant !== $currentDb)) {
            return response()->json(['message' => 'Unauthorized (tenant mismatch)'], 401);
        }
        if ($guard && !in_array($guard, ['user','api'], true)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $user = Auth::guard('user')->user() ?? Auth::guard('api')->user();
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);
        if (!empty($user->is_blocked)) return response()->json(['message' => 'Your account is blocked. Contact support.'], 403);
        if (isset($user->is_active) && !$user->is_active) return response()->json(['message' => 'Your account is not active.'], 403);
        return $next($request);
    }
}
