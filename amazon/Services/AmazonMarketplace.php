<?php

namespace Amazon\Services;

use App\Models\SiteSetting;

/** The real Amazon sites and the currency each of them shows. */
class AmazonMarketplace
{
    /** site => [country codes, currency] */
    private const SITES = [
        'amazon.com' => [['US'], 'USD'],
        'amazon.ca' => [['CA'], 'CAD'],
        'amazon.com.mx' => [['MX'], 'MXN'],
        'amazon.com.br' => [['BR'], 'BRL'],
        'amazon.co.uk' => [['GB', 'UK'], 'GBP'],
        'amazon.ie' => [['IE'], 'EUR'],
        'amazon.de' => [['DE'], 'EUR'],
        'amazon.fr' => [['FR'], 'EUR'],
        'amazon.it' => [['IT'], 'EUR'],
        'amazon.es' => [['ES'], 'EUR'],
        'amazon.nl' => [['NL'], 'EUR'],
        'amazon.com.be' => [['BE'], 'EUR'],
        'amazon.se' => [['SE'], 'SEK'],
        'amazon.pl' => [['PL'], 'PLN'],
        'amazon.com.tr' => [['TR'], 'TRY'],
        'amazon.ae' => [['AE'], 'AED'],
        'amazon.sa' => [['SA'], 'SAR'],
        'amazon.eg' => [['EG'], 'EGP'],
        'amazon.in' => [['IN'], 'INR'],
        'amazon.co.jp' => [['JP'], 'JPY'],
        'amazon.sg' => [['SG'], 'SGD'],
        'amazon.com.au' => [['AU'], 'AUD'],
        'amazon.co.za' => [['ZA'], 'ZAR'],
    ];

    /** "www.amazon.co.uk" for any address on that site; null when it is not a real Amazon site. */
    public static function hostFromUrl(?string $url): ?string
    {
        $site = self::site($url);

        return $site === null ? null : 'www.' . $site;
    }

    /** Currency of the site in the address; null when it is not a real Amazon site. */
    public static function currencyForUrl(?string $url): ?string
    {
        $site = self::site($url);

        return $site === null ? null : self::SITES[$site][1];
    }

    public static function currencyForCountry(?string $country): ?string
    {
        $country = strtoupper(trim((string) $country));
        foreach (self::SITES as [$codes, $currency]) {
            if (in_array($country, $codes, true)) {
                return $currency;
            }
        }

        return null;
    }

    /** "GBP" for "gbp" or "£"; null for anything that does not name one currency, such as a bare "$". */
    public static function currencyCode(mixed $value): ?string
    {
        $value = is_scalar($value) ? strtoupper(trim((string) $value)) : '';
        $value = ['£' => 'GBP', '€' => 'EUR', '₹' => 'INR', 'US$' => 'USD'][$value] ?? $value;

        return preg_match('/^[A-Z]{3}$/', $value) ? $value : null;
    }

    public static function storeCurrency(): string
    {
        return self::currencyCode(SiteSetting::where('group', 'general')->where('key', 'currency')->first()?->value) ?? 'USD';
    }

    /** Prices are saved as store prices without conversion, so another currency must never get through. */
    public static function assertStoreCurrency(?string $currency): void
    {
        $store = self::storeCurrency();
        if ($currency !== null && $currency !== $store) {
            throw new \Exception("This Amazon price is in {$currency}, but your store sells in {$store}. Nothing was saved. Use an Amazon site that shows prices in {$store}.", 422);
        }
    }

    /** Guzzle option: short share links may only lead to Amazon. */
    public static function shareLinkRedirects(): array
    {
        return [
            'track_redirects' => true,
            'protocols' => ['http', 'https'],
            'on_redirect' => function ($request, $response, $uri) {
                $isShareLink = preg_match('/^(?:www\.)?(a\.co|amzn\.to|amzn\.eu|amzn\.asia)$/i', $uri->getHost());
                if (!$isShareLink && self::site((string) $uri) === null) {
                    throw new \RuntimeException('The short link does not lead to Amazon.');
                }
            },
        ];
    }

    private static function site(?string $url): ?string
    {
        $host = strtolower(rtrim((string) parse_url(trim((string) $url), PHP_URL_HOST), '.'));
        foreach (array_keys(self::SITES) as $site) {
            if ($host === $site || str_ends_with($host, '.' . $site)) {
                return $site;
            }
        }

        return null;
    }
}
