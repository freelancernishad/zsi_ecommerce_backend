<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Laravel's "throttle:15,1" counts every throttled route of one visitor in a
 * single bucket, so background calls (session refresh, view tracking) used up
 * the login, coupon and contact limits. Here each route has its own bucket.
 */
class ThrottleRequestsPerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        $name = $route ? implode('|', $route->methods()) . ':' . $route->uri() : '';

        return sha1(parent::resolveRequestSignature($request) . '|' . $name);
    }
}
