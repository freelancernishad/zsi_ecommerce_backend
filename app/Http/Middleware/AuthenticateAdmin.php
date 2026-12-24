<?php

namespace App\Http\Middleware;

// use App\Models\TokenBlacklist; // Import your TokenBlacklist model
use App\Support\AuthCookie;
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
                $response = response()->json(['message' => 'Unauthorized'], 401);
                // Stale/expired/blacklisted cookie: expire it server-side so
                // the browser stops replaying it into a login loop.
                return $request->cookie('admin_token')
                    ? AuthCookie::detachAll($response, 'admin_token')
                    : $response;
            }
            return redirect()->route('admin.login.view');
        }

        // Prevent cross-tenant JWT replay (reject tokens missing tenant_db or belonging to another tenant)
        if ($request->bearerToken()) {
            try {
                $tokenTenant = \Tymon\JWTAuth\Facades\JWTAuth::parseToken()->getPayload()->get('tenant_db');
                $currentDb = \App\Services\TenantDatabaseManager::currentDatabase();
                if (!$tokenTenant || ($currentDb && $tokenTenant !== $currentDb)) {
                    return AuthCookie::detachAll(
                        response()->json(['message' => 'Unauthorized (tenant mismatch)'], 401),
                        'admin_token'
                    );
                }
            } catch (\Throwable $e) {
                return AuthCookie::detachAll(
                    response()->json(['message' => 'Unauthorized'], 401),
                    'admin_token'
                );
            }
        }

        $admin = Auth::guard('admin')->user();
        if ($admin && !empty($admin->password_changed_at)) {
            try {
                $raw = $request->bearerToken() ?? $request->cookie('admin_token');
                $iat = $raw ? \Tymon\JWTAuth\Facades\JWTAuth::setToken($raw)->getPayload()->get('iat') : null;
                if ($iat && (int) $iat < \Illuminate\Support\Carbon::parse($admin->password_changed_at)->timestamp) {
                    return AuthCookie::detachAll(response()->json(['message' => 'Session expired. Please log in again.'], 401), 'admin_token');
                }
            } catch (\Throwable $e) {}
        }

        // M22: cashiers may only use the POS terminal and their own profile.
        $cashierAllowed = $request->is(
                'api/admin/pos/*',
                'api/v1/admin/pos/*',
                'api/auth/admin/me',
                'api/auth/admin/logout',
                'api/auth/admin/check-token',
                'api/auth/admin/session-cookie',
                'api/auth/admin/profile/update',
                'api/auth/admin/change-password',
                'api/admin/profile/*'
            )
            // POS category filter needs a read-only categories list.
            || ($request->isMethod('GET')
                && $request->is('api/admin/categories', 'api/admin/categories/tree'));
        if (($admin->role ?? 'super_admin') === 'cashier' && !$cashierAllowed) {
            return response()->json(['message' => 'Forbidden. Cashier accounts can only use the POS terminal.'], 403);
        }

        return $next($request);
    }
}
