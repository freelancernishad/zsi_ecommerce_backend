<?php

namespace App\Http\Controllers\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use App\Models\ShippingMethod;
use App\Models\Tax;
use Illuminate\Http\Request;

class EcommerceSettingController extends Controller
{
    /**
     * Get settings by group for public use.
     */
    public function getSettingsByGroup($group)
    {
        $allowedPublicGroups = [
            'general',
            'homepage',
            'seo',
            'font-family',
            'font_family',
            'chat',
            'footer',
            'navigation',
            'store-notice',
            'policies',
            'social',
            'announcement',
            'payments',
            'shipping',
            'tax_sources',
            'sitemap',
            'robots',
        ];

        if (!in_array((string) $group, $allowedPublicGroups, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Settings group not found.',
            ], 404);
        }

        $settings = SiteSetting::where('group', $group)
            ->get()
            ->pluck('value', 'key')
            ->toArray();

        if ($group === 'general') {
            $announcementSettings = SiteSetting::where('group', 'announcement')
                ->get()
                ->pluck('value', 'key')
                ->toArray();

            $settings = array_merge([
                'store_notice' => '',
                'store_notice_enabled' => '0',
            ], $settings, $announcementSettings);
        }

        // NEVER expose any secret, password, key, or token in public settings responses
        foreach (array_keys($settings) as $key) {
            if (preg_match('/(password|secret|api_key|private_key|access_token|webhook|app_key|app_secret|passwd|token)/i', (string) $key)) {
                unset($settings[$key]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => $settings
        ]);
    }

    /**
     * Get active shipping methods.
     */
    public function getShippingMethods()
    {
        $methods = ShippingMethod::where('is_active', true)->get();

        return response()->json([
            'success' => true,
            'data' => $methods
        ]);
    }

    /**
     * Get all tax rates.
     */
    public function getTaxRates()
    {
        $taxes = Tax::all();

        $rawSources = SiteSetting::where('group', 'tax_sources')
            ->pluck('value', 'key')
            ->toArray();

        $taxSources = [
            'tax_source_manual' => filter_var($rawSources['tax_source_manual'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'tax_source_cj' => filter_var($rawSources['tax_source_cj'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tax_source_shopify' => filter_var($rawSources['tax_source_shopify'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tax_source_amazon' => filter_var($rawSources['tax_source_amazon'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        return response()->json([
            'success' => true,
            'data' => $taxes,
            'tax_sources' => $taxSources
        ]);
    }
}
