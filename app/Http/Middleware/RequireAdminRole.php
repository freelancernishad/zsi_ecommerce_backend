<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Role gate for sensitive admin actions (M22).
 *
 * Usage:
 *   'admin.role:super_admin'          — only super_admin, every method
 *   'admin.role:admin,super_admin'    — admin or super_admin
 *   'admin.role:write,super_admin'    — reads open to any (non-cashier) admin,
 *                                       writes (POST/PUT/PATCH/DELETE) super_admin only
 *
 * Must run after AuthenticateAdmin (or auth:admin). A missing role
 * (pre-migration row) is treated as super_admin so existing admins
 * are never locked out.
 */
class RequireAdminRole
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $writeOnly = false;
        if (($roles[0] ?? null) === 'write') {
            $writeOnly = true;
            array_shift($roles);
        }

        if ($writeOnly && in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $admin = Auth::guard('admin')->user();
        $role = $admin?->role ?? 'super_admin';

        if (!$admin || !in_array($role, $roles, true)) {
            return response()->json(['message' => 'Forbidden. Your role does not allow this action.'], 403);
        }

        return $next($request);
    }
}
