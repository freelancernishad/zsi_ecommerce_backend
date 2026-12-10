<?php

namespace App\Http\Middleware;

// use App\Models\TokenBlacklist; // Import your TokenBlacklist model
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticateAdmin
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
        // $token = $request->bearerToken();

        // // Check if the token is blacklisted
        // if ($token && TokenBlacklist::where('token', $token)->exists()) {
        //     return response()->json([], 401);
        // }

        // Check if the user is authenticated
        if (!Auth::guard('admin')->check()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Unauthorized'], 401);
            }
            return redirect()->route('admin.login.view');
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

        return $next($request);
    }
}
