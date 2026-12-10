<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CachePublicApiResponse
{
    /**
     * Add Cache-Control: public headers on safe read-only storefront GET endpoints
     * so Cloudflare / CDN edge caches them instead of hitting PHP on every request (#29).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            $request->isMethod('GET') &&
            $response->getStatusCode() === 200 &&
            !$request->headers->has('Authorization') &&
            $request->is(
                'api/home',
                'api/ecommerce/products*',
                'api/ecommerce/categories*',
                'api/ecommerce/brands*',
                'api/ecommerce/settings*',
                'api/ecommerce/shipping-methods*',
                'api/ecommerce/tax-rates*',
                'api/ecommerce/pages*',
                'api/ecommerce/page-meta*',
                'api/public/*'
            )
        ) {
            $response->headers->set('Cache-Control', 'public, s-maxage=60, stale-while-revalidate=30');
        }

        return $response;
    }
}
