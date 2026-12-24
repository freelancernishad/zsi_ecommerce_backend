<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Services\TenantSitemapService;
use Illuminate\Http\Request;

class AdminSeoFilesController extends Controller
{
    public function __construct(private readonly TenantSitemapService $sitemapService)
    {
    }

    /**
     * GET /api/admin/settings/sitemap
     */
    public function getSitemap(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $html = $this->sitemapService->getHtmlSitemapData(5);
        $index = $this->sitemapService->getSitemapIndexData($baseUrl);

        return response()->json([
            'success' => true,
            'data' => [
                ...$html,
                'storefront_url' => $baseUrl,
                'xml_index_url' => $index['index_url'],
                'xml_sitemaps' => $index['sitemaps'],
                'total_xml_urls' => $index['total_urls'],
            ],
        ]);
    }

    /**
     * POST /api/admin/settings/sitemap
     */
    public function saveSitemap(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $this->sitemapService->saveSitemapConfig($request->all());

        $html = $this->sitemapService->getHtmlSitemapData(5);
        $index = $this->sitemapService->getSitemapIndexData($baseUrl);

        return response()->json([
            'success' => true,
            'message' => 'Sitemap settings saved and XML index synced automatically.',
            'data' => [
                ...$html,
                'storefront_url' => $baseUrl,
                'xml_index_url' => $index['index_url'],
                'xml_sitemaps' => $index['sitemaps'],
                'total_xml_urls' => $index['total_urls'],
            ],
        ]);
    }

    /**
     * POST /api/admin/settings/sitemap/regenerate
     */
    public function regenerateSitemap(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $index = $this->sitemapService->regenerate($baseUrl);
        $html = $this->sitemapService->getHtmlSitemapData(5);

        return response()->json([
            'success' => true,
            'message' => 'XML & HTML sitemap index regenerated for this tenant.',
            'data' => [
                ...$html,
                'storefront_url' => $baseUrl,
                'xml_index_url' => $index['index_url'],
                'xml_sitemaps' => $index['sitemaps'],
                'total_xml_urls' => $index['total_urls'],
            ],
        ]);
    }

    /**
     * GET /api/admin/settings/robots
     */
    public function getRobots(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $config = $this->sitemapService->getRobotsConfig($baseUrl);

        return response()->json([
            'success' => true,
            'data' => $config,
        ]);
    }

    /**
     * POST /api/admin/settings/robots
     */
    public function saveRobots(Request $request)
    {
        $baseUrl = $this->sitemapService->resolveStorefrontBaseUrl($request);
        $config = $this->sitemapService->saveRobotsConfig($request->all(), $baseUrl);

        return response()->json([
            'success' => true,
            'message' => 'robots.txt rules saved and published!',
            'data' => $config,
        ]);
    }
}
