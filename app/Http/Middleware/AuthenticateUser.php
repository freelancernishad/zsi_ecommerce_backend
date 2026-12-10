<?php

namespace App\Http\Middleware;

// use App\Models\TokenBlacklist; // Import your TokenBlacklist model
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
        // Get the Bearer token from the Authorization header
        $token = $request->bearerToken();

        // Check if the token is blacklisted
        if ($token) {
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('token_blacklists') && \App\Models\TokenBlacklist::where('token', $token)->exists()) {
                    return response()->json(['message' => 'Token has been revoked'], 401);
                }
            } catch (\Throwable $e) {
                // Ignore if token_blacklists table is unavailable
            }
        }

        // Check if the user is authenticated (supports both 'user' and 'api' JWT guards)
        $user = Auth::guard('user')->user() ?? Auth::guard('api')->user();
        if (!$user) {
            return response()->json([], 401);
        }

        // Prevent cross-tenant JWT replay (reject tokens missing tenant_db or belonging to another tenant)
        if ($request->bearerToken()) {
            try {
                $tokenTenant = \Tymon\JWTAuth\Facades\JWTAuth::parseToken()->getPayload()->get('tenant_db');
                $currentDb = \App\Services\TenantDatabaseManager::currentDatabase();
                if (!$tokenTenant || ($currentDb && $tokenTenant !== $currentDb)) {
                    return response()->json(['message' => 'Unauthorized (tenant mismatch)'], 401);
                }
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Unauthorized'], 401);
            }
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
