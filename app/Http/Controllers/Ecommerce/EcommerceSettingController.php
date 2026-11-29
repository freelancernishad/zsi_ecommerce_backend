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

        if ($group === 'payments') {
            // NEVER expose sensitive secret keys in public API response
            $sensitiveKeys = [
                'stripe_secret_key',
                'stripe_webhook_secret',
                'bkash_app_key',
                'bkash_app_secret',
                'bkash_username',
                'bkash_password',
                'sslcommerz_store_id',
                'sslcommerz_store_passwd',
                'zsi_pay_api_secret',
                'zsi_pay_webhook_secret',
            ];
            foreach ($sensitiveKeys as $key) {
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
