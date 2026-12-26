<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class LocationController extends Controller
{
    /**
     * Fetch all countries
     */
    public function getCountries()
    {
        $countries = Cache::get('countries_list_v2');
        if (!$countries && !Cache::has('countries_list_down')) {
            try {
                $response = Http::connectTimeout(3)->timeout(5)->get('https://countriesnow.space/api/v0.1/countries/iso');
                $countries = $response->successful() ? $response->json('data') : null;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Country list not loaded: ' . $e->getMessage());
            }

            if (is_array($countries) && $countries) {
                Cache::put('countries_list_v2', $countries, 86400);
                Cache::forever('countries_list_last_good', $countries);
            } else {
                // Only good lists are kept for a day. After an error, ask again in a minute.
                $countries = null;
                Cache::put('countries_list_down', true, 60);
            }
        }

        $countries = $countries ?: Cache::get('countries_list_last_good');

        return $countries
            ? response()->json(['status' => 'success', 'data' => $countries])
            : response()->json(['status' => 'error', 'message' => 'The country list is not available right now. Please try again.', 'data' => []], 503);
    }

    /**
     * Fetch states for a given country
     */
    public function getStates(Request $request)
    {
        $countryInput = $request->query('country');
        if (!is_string($countryInput) || $countryInput === '' || strlen($countryInput) > 100) {
            return response()->json([
                'status' => 'error', 
                'message' => 'Country is required',
                'isError' => true
            ], 400);
        }

        // Map common ISO codes to full names for external API compatibility
        $mapping = [
            'USA' => 'United States',
            'US'  => 'United States',
            'UK'  => 'United Kingdom',
            'BD'  => 'Bangladesh',
            'UAE' => 'United Arab Emirates',
            'KSA' => 'Saudi Arabia',
        ];

        $country = $mapping[strtoupper($countryInput)] ?? $countryInput;
        $cacheKey = "states_list_" . Str::slug($country);

        // Check if cached
        if (Cache::has($cacheKey)) {
            return response()->json([
                'status' => 'success',
                'data' => Cache::get($cacheKey)
            ]);
        }

        try {
            $response = Http::connectTimeout(3)->timeout(5)->post('https://countriesnow.space/api/v0.1/countries/states', [
                'country' => $country
            ]);
            
            if ($response->successful()) {
                $data = $response->json();
                $states = $data['data']['states'] ?? [];
                
                // An empty list may be a fault of the provider: keep it only for a short time.
                Cache::put($cacheKey, $states, $states ? 86400 : 300);

                return response()->json([
                    'status' => 'success',
                    'data' => $states
                ]);
            }

            $errorData = $response->json();
            return response()->json([
                'status' => 'error', 
                'message' => $errorData['msg'] ?? 'Country not found or provider error',
                'isError' => true,
                'data' => []
            ], $response->status() >= 400 && $response->status() < 600 ? $response->status() : 500);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error', 
                'message' => 'Failed to connect to location provider',
                'isError' => true,
                'error' => \App\Support\PublicError::text($e, 'The states of this country could not be loaded.')
            ], 500);
        }
    }

    /**
     * Fetch couriers for a given country
     */
    public function getCouriers(Request $request)
    {
        $country = $request->query('country');
        $countryUpper = strtoupper($country);

        // Curated List of Couriers with Tracking URL Templates
        $couriers = [
            'USA' => [
                ['name' => 'FedEx', 'url' => 'https://www.fedex.com/fedextrack/?trknbr={id}'],
                ['name' => 'DHL Express', 'url' => 'https://www.dhl.com/en/express/tracking.html?AWB={id}'],
                ['name' => 'UPS', 'url' => 'https://www.ups.com/track?loc=en_US&tracknum={id}'],
                ['name' => 'USPS', 'url' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels={id}'],
            ],
            'BD' => [
                ['name' => 'Pathao', 'url' => 'https://pathao.com/courier/tracking?consignment_id={id}'],
                ['name' => 'RedX', 'url' => 'https://redx.com.bd/track?trackingId={id}'],
                ['name' => 'Steadfast Courier', 'url' => 'https://steadfast.com.bd/t/{id}'],
                ['name' => 'Paperfly', 'url' => 'https://www.paperfly.com.bd/delivery-order-tracking.php?order_id={id}'],
                ['name' => 'Sundarban Courier', 'url' => 'https://sundarbancourierltd.com/tracking?cn={id}'],
            ],
            'INTERNATIONAL' => [
                ['name' => 'Aramex', 'url' => 'https://www.aramex.com/express/track-results?ShipmentNumber={id}'],
                ['name' => 'DPD', 'url' => 'https://www.dpd.com/tracking/(lang)/en_US?parcel={id}'],
            ]
        ];

        $suggested = [];
        if ($countryUpper === 'USA' || $countryUpper === 'UNITED STATES') {
            $suggested = $couriers['USA'];
        } elseif ($countryUpper === 'BD' || $countryUpper === 'BANGLADESH') {
            $suggested = $couriers['BD'];
        } else {
            $suggested = array_merge($couriers['USA'], $couriers['BD'], $couriers['INTERNATIONAL']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $suggested
        ]);
    }
}
