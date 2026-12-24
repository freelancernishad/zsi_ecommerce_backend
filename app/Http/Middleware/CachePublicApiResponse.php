<?php

namespace App\Http\Middleware;

use App\Services\TenantDatabaseManager;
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

        // If a cross-tenant request arrives via X-Tenant-Domain or Origin header without an explicit
        // ?tenant= query parameter, do not mark it public because CDN cache keys ignore those headers.
        if (!$request->query->has('tenant') && $this->isCrossTenantHeaderRequest($request)) {
            return $response;
        }

        if (
            $request->isMethod('GET') &&
            $response->getStatusCode() === 200 &&
            !$request->headers->has('Authorization') &&
            !$request->headers->has('X-Session-Id') &&
            !$request->filled('session_id') &&
            // CORS answers depend on Origin and CDNs ignore Vary. Only the
            // storefront server's own calls (?ssr=1) are cached publicly, so the
            // copy without CORS headers has its own URL and browsers never get it.
            $request->query('ssr') === '1' &&
            !$request->headers->has('Origin') &&
            !$request->headers->has('Referer') &&
            !$request->headers->has('X-Forwarded-Host') &&
            !$request->headers->has('Cookie') && empty($request->cookies->all()) &&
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
                'api/ecommerce/sitemap*',
                'api/ecommerce/html-sitemap',
                'api/ecommerce/robots-txt',
                'api/ecommerce/resolve-path*',
                'api/public/*'
            )
        ) {
            $response->headers->set('Cache-Control', 'public, s-maxage=60, stale-while-revalidate=30');
            $response->headers->set('Vary', 'Host, Origin, X-Tenant-Domain, Referer, X-Forwarded-Host');
        }

        return $response;
    }

    private function isCrossTenantHeaderRequest(Request $request): bool
    {
        $host = TenantDatabaseManager::normalizeDomain($request->getHost());
        $hostRoot = $host && str_starts_with($host, 'api.') ? substr($host, 4) : $host;

        foreach (['X-Tenant-Domain', 'Origin', 'Referer', 'X-Forwarded-Host'] as $headerName) {
            $raw = $request->header($headerName);
            if (!$raw) {
                continue;
            }
            $headerDomain = TenantDatabaseManager::normalizeDomain($raw);
            if ($headerDomain && $hostRoot && $headerDomain !== $hostRoot && $headerDomain !== $host) {
                return true;
            }
        }

        return false;
    }
}
