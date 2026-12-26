<?php

namespace App\Support;

use App\Models\SiteSetting;

/** The store's own address in parts, for the tax of till (POS) sales. */
class StoreAddress
{
    private const US_STATES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado',
        'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia',
        'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas',
        'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts',
        'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana',
        'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico',
        'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma',
        'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
        'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
        'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];

    /** Null when the country is not known. The separate settings win over the one-line address. */
    public static function get(): ?array
    {
        $set = SiteSetting::where('group', 'general')
            ->whereIn('key', ['store_address', 'store_country', 'store_state', 'store_city', 'store_postal_code'])
            ->pluck('value', 'key');
        $parts = self::parse((string) $set->get('store_address')) ?? [];
        foreach (['country' => 'store_country', 'state' => 'store_state', 'city' => 'store_city', 'postalCode' => 'store_postal_code'] as $part => $key) {
            if (trim((string) $set->get($key)) !== '') {
                $parts[$part] = trim((string) $set->get($key));
            }
        }

        return empty($parts['country']) ? null
            : $parts + ['state' => '', 'city' => '', 'postalCode' => '', 'addressLine1' => ''];
    }

    /** "12 Main St, Austin, TX 78701, USA" in parts; null when no country can be read from it. */
    public static function parse(string $text): ?array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/[,\r\n]+/', $text)), 'strlen'));
        $last = $parts ? $parts[count($parts) - 1] : '';
        // A bare two-letter ending is a US state ("Austin, CA"), not a country, except US itself.
        $country = strlen($last) > 2 || in_array(strtoupper($last), ['US', 'UK'], true) ? CountryCode::fromName($last) : null;
        // "Atlanta, Georgia" without a country is the US state too.
        if ($country === 'GE' && count($parts) < 3) {
            $country = null;
        }
        if ($country) {
            array_pop($parts);
        }

        if (!$country || $country === 'US') {
            $rest = implode(', ', $parts);
            $names = implode('|', array_map('preg_quote', self::US_STATES));
            $codes = implode('|', array_keys(self::US_STATES));
            if (preg_match("/^(?:(.*?)[\\s,]+)?((?i:$names)|(?:$codes))[\\s,]+(\\d{5}(?:-\\d{4})?)$/u", $rest, $m)
                || ($country && preg_match("/^(?:(.*?)[\\s,]+)?((?i:$names)|(?:$codes))()$/u", $rest, $m))) {
                $before = array_map('trim', explode(',', $m[1]));
                $state = strlen($m[2]) === 2 ? strtoupper($m[2])
                    : array_search(strtolower($m[2]), array_map('strtolower', self::US_STATES), true);

                return ['country' => 'US', 'state' => $state, 'city' => array_pop($before),
                    'postalCode' => $m[3], 'addressLine1' => implode(', ', $before)];
            }

            return $country ? ['country' => 'US', 'addressLine1' => $rest] : null;
        }

        $city = (string) array_pop($parts);
        $postalCode = preg_match('/\d[\dA-Z -]*$/', $city, $m) ? trim($m[0]) : '';

        return ['country' => $country, 'city' => trim(str_replace($postalCode, '', $city), ' -'),
            'postalCode' => $postalCode, 'addressLine1' => implode(', ', $parts)];
    }
}
