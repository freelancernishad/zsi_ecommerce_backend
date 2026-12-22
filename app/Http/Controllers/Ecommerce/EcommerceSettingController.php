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

        // F3: Explicit allowlist for payments group; broad denylist + *_key default-deny for all other groups.
        if ($group === 'payments') {
            $allowedPaymentKeys = [
                'cod_enabled',
                'cod_instructions',
                'cod_extra_fee',
                'stripe_enabled',
                'stripe_card_enabled',
                'stripe_checkout_session_enabled',
                'stripe_publishable_key',
                'stripe_mode',
                'stripe_apple_pay_enabled',
                'stripe_google_pay_enabled',
                'stripe_link_enabled',
                'stripe_bank_enabled',
                'stripe_amazon_pay_enabled',
                'paypal_enabled',
                'paypal_mode',
                'paypal_client_id',
                'bkash_enabled',
                'sslcommerz_enabled',
                'googlepay_enabled',
                'zsi_pay_enabled',
                'zsi_pay_mode',
                'zsi_pay_base_url',
                'zsi_pay_project_id',
                'zsi_pay_sandbox',
                'manual_payment_enabled',
                'manual_payment_instructions',
                'currency',
                'currency_symbol',
            ];
            $settings = array_intersect_key($settings, array_flip($allowedPaymentKeys));
        } else {
            $publicKeyAllowlist = [
                'stripe_publishable_key',
                'recaptcha_site_key',
            ];
            foreach (array_keys($settings) as $key) {
                $keyStr = (string) $key;
                if (in_array($keyStr, $publicKeyAllowlist, true)) {
                    continue;
                }
                if (
                    preg_match('/(password|secret|private|token|webhook|passwd|credential|signature|client_secret|access_key|auth_key|license|api_key|app_key|app_secret|encryption)/i', $keyStr)
                    || str_ends_with(strtolower($keyStr), '_key')
                ) {
                    unset($settings[$key]);
                }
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
