<?php

namespace App\Http\Controllers\Ecommerce;

use App\Http\Controllers\Controller;
use App\Services\TenantSitemapService;
use Illuminate\Http\Request;

class EcommerceSeoFilesController extends Controller
{
    public function __construct(private readonly TenantSitemapService $sitemapService)
    {
    }

    /**
     * Public XML Sitemap Index data for the current tenant.
     * GET /api/ecommerce/sitemap-index
     */
    public function sitemapIndex(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $data = $this->sitemapService->getSitemapIndexData($baseUrl);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Public XML Sitemap URLs for a single section (pages, categories, products, blog, policies).
     * GET /api/ecommerce/sitemap-section/{section}
     */
    public function sitemapSection(Request $request, string $section)
    {
        $rawSlug = strtolower(trim($section));
        $page = 1;
        $xmlSlug = $rawSlug;
        if (preg_match('/^(.+)-(\d+)$/', $rawSlug, $m) && array_key_exists($m[1], TenantSitemapService::XML_SLUG_TO_SECTION)) {
            $xmlSlug = $m[1];
            $page = max(1, (int) $m[2]);
        }
        if (!array_key_exists($xmlSlug, TenantSitemapService::XML_SLUG_TO_SECTION)) {
            return response()->json([
                'success' => false,
                'message' => 'Sitemap section not found.',
            ], 404);
        }

        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $urls = $this->sitemapService->getXmlSectionUrls($xmlSlug, 5000, $page);

        return response()->json([
            'success' => true,
            'data' => [
                'section' => $rawSlug,
                'page' => $page,
                'base_url' => $baseUrl,
                'urls' => $urls,
            ],
        ]);
    }

    /**
     * Public HTML Sitemap configuration & links for the current tenant storefront.
     * GET /api/ecommerce/html-sitemap
     */
    public function htmlSitemap(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $html = $this->sitemapService->getHtmlSitemapData();
        $index = $this->sitemapService->getSitemapIndexData($baseUrl);

        return response()->json([
            'success' => true,
            'data' => [
                ...$html,
                'base_url' => $baseUrl,
                'xml_index_url' => $index['index_url'],
                'xml_sitemaps' => $index['sitemaps'],
            ],
        ]);
    }

    /**
     * Public robots.txt content for the current tenant.
     * GET /api/ecommerce/robots-txt
     */
    public function robotsTxt(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $config = $this->sitemapService->getRobotsConfig($baseUrl);

        if ($request->query('format') === 'raw') {
            return response($config['raw_text'], 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Vary' => 'Host, X-Tenant-Domain',
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $config,
        ]);
    }
}
