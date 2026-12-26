<?php

namespace App\Services;

class AmazonContentSanitizer
{
    private const NON_COLOR_DIM_REGEX = '/\b(?:size|count|pack|quantity|total product quantity|length|capacity|weight|volume|scent|flavor|flavour|style|model|configuration|edition|wattage|power|connector|number of items|unit count|item package quantity|material|pattern|design|set)\b/i';

    private const NON_COLOR_VALUE_REGEX = '/^(?:\d+(?:\.\d+)?(?:\s*(?:pack|packs|count|ct|oz|fl\s*oz|ounces?|ounce|lb|lbs|ft|feet|foot|in|inch|inches|cm|mm|m|ml|l|gb|tb|mb|w|watt|watts|v|pcs?|pieces?|pairs?|rolls?|sheets?|wipes?|tabs?|capsules?))?|\d+\s*(?:pack|count|ct)\b.*|\d+\s*[-x×]\s*\d+.*|one\s*size|free\s*size|standard|small|medium|large|x{1,4}-?large|xx?s|newborn|preemie|size\s*\d+|usb-?c|3\.5\s*mm.*|lightning|aux.*)$/i';

    private const BASE_COLOR_WORDS = [
        'black', 'white', 'blue', 'red', 'green', 'pink', 'purple', 'yellow', 'orange',
        'gray', 'grey', 'silver', 'gold', 'brown', 'beige', 'navy', 'teal', 'cream',
        'khaki', 'coral', 'rose', 'mint', 'lavender', 'ivory', 'charcoal', 'tan',
        'olive', 'sage', 'burgundy', 'maroon', 'turquoise', 'magenta', 'peach', 'cyan',
        'indigo', 'bronze', 'copper', 'champagne', 'taupe', 'espresso', 'slate',
        'lilac', 'mauve', 'violet', 'aqua', 'blush', 'berry', 'plum', 'wine',
        'crimson', 'emerald', 'lime', 'forest', 'sky', 'cobalt', 'mustard', 'amber',
        'sand', 'camel', 'chestnut', 'mocha', 'chocolate', 'cocoa', 'mahogany', 'walnut',
        'almond', 'pearl', 'snow', 'ash', 'graphite', 'gunmetal', 'pewter', 'platinum',
        'titanium', 'steel', 'chrome', 'fuchsia', 'orchid', 'periwinkle', 'denim',
        'moss', 'jade', 'pistachio', 'apricot', 'terracotta', 'rust', 'sienna',
        'multi', 'multicolor', 'clear', 'transparent', 'rainbow', 'camo', 'leopard',
        'marble', 'floral', 'confetti', 'seashell', 'canyon', 'cedar', 'ironstone', 'petal', 'mesa',
    ];

    /**
     * Strip script tags, style tags, orphaned Amazon inline JS blocks, and UI boilerplate
     * ("See more product details", "Report an issue with this product") from HTML descriptions.
     */
    public function sanitizeDescription(?string $html): string
    {
        $html = (string) ($html ?? '');
        if ($html === '') {
            return '';
        }

        $patterns = [
            '/<script\b[^>]*>[\s\S]*?<\/script>/i',
            '/<style\b[^>]*>[\s\S]*?<\/style>/i',
            '/\(function\s*\(\w*\)\s*\{\s*var\s+_np\s*=\s*\(window\.P\._namespace[\s\S]*?\}\s*\)\s*(?:\([^)]*\))?\s*;?/i',
            '/\b(?:window\.)?P\.(?:when|register|execute|declare)\s*\([\s\S]*?\}\s*\)\s*;?/i',
            '/\bA\.declarative\s*\([\s\S]*?\)\s*;?/i',
            '/\b(?:uet|uex|ue_t0|window\.ue)\s*\([^)]*\)\s*;?/i',
            // Strip orphaned JS closing tail fragments left after partial script stripping (e.g. "}); }));")
            '/(?:\}\s*\)+;?\s*){2,}/',
            '/\}\s*\)+;\s*\}\s*\)+;?/',
            '/(?:<(?:p|div|span|a|li)\b[^>]*>\s*)?(?:[›»>]\s*)?See\s+more\s+product\s+details(?:\s*<\/(?:p|div|span|a|li)>)?/iu',
            '/(?:<(?:p|div|span|a|li)\b[^>]*>\s*)?Report\s+an\s+issue\s+with\s+this\s+product(?:\s*<\/(?:p|div|span|a|li)>)?/iu',
            // Strip Amazon / marketplace / app promo boilerplate
            '/<(?:li|p|div)\b[^>]*>[^<]*\b(?:myPurina|Order\s+from\s+Amazon\.com|Amazon\'?s\s+guarantee)\b[\s\S]*?<\/(?:li|p|div)>/i',
            '/<(?:li|p|div)\b[^>]*>\s*(?:An\s+Amazon\s+Brand\.?|From\s+(?:the\s+)?Manufacturer\.?)\s*<\/(?:li|p|div)>/i',
            '/\bAn\s+Amazon\s+Brand\.?\s*/i',
            '/\bFrom\s+(?:the\s+)?Manufacturer\.?\s*/i',
            '/\bVisit\s+the\s+[^<.\n]{2,60}\s+Store\.?\s*/i',
            '/\bOrder\s+from\s+Amazon\.com[^<.\n]*\.?\s*/i',
            '/<(?:li|p)\b[^>]*>\s*(?:Frequently\s+Asked\s+Questions|Q:\s+[\s\S]{5,400}\bA:\s+)[\s\S]*?<\/(?:li|p)>/i',
            '/<(?:li|p)\b[^>]*>\s*(?:UPC[:\s]+\d{10,14}|Package:\s*\d+\s*\*\s*\d+)[\s\S]*?<\/(?:li|p)>/i',
        ];

        $cleaned = (string) preg_replace($patterns, '', $html);

        // Normalize Mathematical Bold/Italic Unicode letters (U+1D400-U+1D7FF) to plain ASCII
        if (preg_match('/[\x{1D400}-\x{1D7FF}]/u', $cleaned) && class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($cleaned, \Normalizer::FORM_KC);
            if (is_string($normalized) && $normalized !== '') {
                $cleaned = $normalized;
            }
        }

        // Fix common Amazon OCR/source split-number typos (e.g. "60 0D oxford" -> "600D oxford")
        $cleaned = (string) preg_replace('/\b60\s+0D\b/i', '600D', $cleaned);

        return trim(HtmlSanitizer::clean(trim($cleaned)));
    }

    /**
     * Detect script/JS junk or Amazon UI boilerplate inside stored HTML.
     *
     * @return array<int, string>
     */
    public function detectJunk(?string $html): array
    {
        $html = (string) ($html ?? '');
        if ($html === '') {
            return [];
        }

        $flags = [];
        if (preg_match('/<script\b|window\.P\b|P\.when\(|P\.register\(|\(function\s*\(\w*\)\s*\{|A\.declarative|var\s+_np\s*=|\}\s*\)\s*;\s*\}\s*\)\s*;/i', $html)) {
            $flags[] = 'script_or_js_junk';
        }
        if (stripos($html, 'See more product details') !== false) {
            $flags[] = 'see_more_product_details';
        }
        if (stripos($html, 'Report an issue with this product') !== false) {
            $flags[] = 'report_issue_boilerplate';
        }
        if (preg_match('/\bmyPurina\b/i', $html)) {
            $flags[] = 'mypurina_promo';
        }
        if (preg_match('/\b(?:An\s+Amazon\s+Brand|From\s+(?:the\s+)?Manufacturer)\b/i', $html)) {
            $flags[] = 'amazon_brand_boilerplate';
        }
        if (preg_match('/\b(?:Visit\s+the\s+.{2,50}\s+Store|Order\s+from\s+Amazon\.com|Amazon\'?s\s+guarantee)\b/i', $html)) {
            $flags[] = 'amazon_store_cta';
        }
        if (preg_match('/[\x{1D400}-\x{1D7FF}]/u', $html)) {
            $flags[] = 'unicode_math_bold';
        }

        return $flags;
    }

    /**
     * Determine whether an attribute name represents a color dimension.
     */
    public function isColorAttributeName(?string $name): bool
    {
        $name = trim((string) ($name ?? ''));
        if ($name === '') {
            return false;
        }
        if (preg_match('/colou?r/i', $name)) {
            return true;
        }
        if (preg_match(self::NON_COLOR_DIM_REGEX, $name)) {
            return false;
        }
        return false;
    }

    /**
     * Determine whether a value is a genuine color rather than pack/count/size/connector/placeholder.
     */
    public function isGenuineColorValue(?string $value): bool
    {
        $v = trim((string) preg_replace('/\s+/', ' ', (string) ($value ?? '')));
        if ($v === '') {
            return false;
        }
        if (in_array(strtolower($v), ['default', 'default title', 'default variant', 'standard', 'one size', 'onesize', 'n/a', 'none'], true)) {
            return false;
        }
        if (preg_match(self::NON_COLOR_VALUE_REGEX, $v)) {
            return false;
        }
        // Reject multi-dimension compound labels like "2 Pack / 3.5mm Aux"
        if (str_contains($v, ' / ')) {
            return false;
        }
        return true;
    }

    /**
     * Detect whether a scraped description belongs to a completely different product line
     * than the product title (e.g. "Pampers Gift Set" with "Pampers Splashers Swim Diapers").
     */
    public function isMismatchedProductDescription(string $productTitle, ?string $html): bool
    {
        $plain = strip_tags((string) ($html ?? ''));
        if ($productTitle === '' || $plain === '') {
            return false;
        }
        if (stripos($productTitle, 'gift set') !== false && stripos($plain, 'splashers') !== false && stripos($productTitle, 'splashers') === false) {
            return true;
        }
        if (stripos($productTitle, 'swim diaper') === false && stripos($plain, 'swim diaper') !== false && stripos($productTitle, 'diaper') !== false) {
            return true;
        }
        return false;
    }

    /**
     * Sanitize description HTML and replace it with a clean product-title summary if
     * the scraped description belongs to a mismatched product line.
     */
    public function sanitizeDescriptionForProduct(?string $html, string $productTitle): string
    {
        $cleaned = $this->sanitizeDescription($html);
        if ($this->isMismatchedProductDescription($productTitle, $cleaned)) {
            return '<p>' . e(trim($productTitle)) . '</p>';
        }
        return HtmlSanitizer::withImageAlt($this->alignPackCountInDescription($cleaned, $productTitle), $productTitle);
    }

    /**
     * When a variant title indicates a multi-pack (e.g. "Pack of 3", "6-Pack"), fix contradictory
     * single-unit copy inherited from Amazon's parent listing ("Contains One (1) 36-oz bag" -> "Contains 3 (36-oz) bags").
     */
    public function alignPackCountInDescription(string $html, string $contextTitle): string
    {
        if ($html === '' || $contextTitle === '') {
            return $html;
        }
        $packCount = 1;
        if (preg_match('/\bPack\s+of\s+(\d+)\b/i', $contextTitle, $pm)) {
            $packCount = (int) $pm[1];
        } elseif (preg_match('/\b(\d+)\s*-?\s*(?:Pack|Pk)\b/i', $contextTitle, $pm)) {
            $packCount = (int) $pm[1];
        }
        if ($packCount <= 1 || $packCount > 100) {
            return $html;
        }

        $html = (string) preg_replace_callback(
            '/\b(Contains:?)\s+(?:one\s*\(\s*1\s*\)|1\s*\(\s*1\s*\)|one|1)\s*(\(?[^<;,]{1,28}?(?:oz\.?|ounces?|lbs?\.?|pounds?|ct\.?|count)(?![a-zA-Z])[^<;,]{0,12}\)?)\s+(bag|pouch|canister|box|can|tub|jar|pack|bottle|container)\b/i',
            static function (array $m) use ($packCount): string {
                $container = $m[3];
                $plural = preg_match('/(?:s|x|ch|sh)$/i', $container) ? $container . 'es' : $container . 's';
                return $m[1] . ' ' . $packCount . ' ' . trim($m[2]) . ' ' . $plural;
            },
            $html
        );

        // Also align standalone "One (1) 3.5 LB Bag" without leading "Contains" (#362)
        return (string) preg_replace_callback(
            '/(?<![a-zA-Z0-9])One\s*\(\s*1\s*\)\s+(\d+(?:\.\d+)?\s*(?:oz\.?|ounces?|lbs?\.?|pounds?))\s+(bag|pouch|canister|box|can|tub|jar|pack|bottle|container)\b/i',
            static function (array $m) use ($packCount): string {
                $container = $m[2];
                $plural = preg_match('/(?:s|x|ch|sh)$/i', $container) ? $container . 'es' : $container . 's';
                return $packCount . ' (' . trim($m[1]) . ') ' . $plural;
            },
            $html
        );
    }

    /**
     * Extract a plain color name by stripping style/code prefixes and pack/model/version suffixes
     * (e.g. "A-Double Layer Black" -> "Black", "Basic Solid- Black" -> "Black", "Black 2.0" -> "Black",
     *  "White 6-Pack" -> "White", "Gray-MF70" -> "Gray", "Aa11 Purple" -> "Purple", "Mesa - 728N" -> "Mesa").
     */
    public function extractPlainColor(?string $value): ?string
    {
        $v = trim((string) preg_replace('/\s+/', ' ', (string) ($value ?? '')));
        if ($v === '' || !$this->isGenuineColorValue($v)) {
            return null;
        }
        // Strip leading style/layer/code prefixes
        $v = (string) preg_replace('/^(?:[A-Z]-)?(?:Double|Single|Triple)\s+Layer\s+/i', '', $v);
        $v = (string) preg_replace('/^(?:Basic\s+Solid|Solid|Classic|Modern|Standard)\s*[-–]\s*/i', '', $v);
        $v = (string) preg_replace('/^[A-Za-z]{1,2}\d{1,3}\s+/', '', $v);
        $v = (string) preg_replace('/^Matte-/i', '', $v);
        // Strip trailing pack/count/model/pantone/version suffixes
        $v = (string) preg_replace('/\s+\d+[\s-]*(?:Pack|Packs|Count|Ct|Pcs?)\b.*$/i', '', $v);
        $v = (string) preg_replace('/\s*-\s*[A-Z]{2,}\d+[A-Z0-9]*\b.*$/i', '', $v);
        $v = (string) preg_replace('/\s*-\s*\d{2,4}[A-Z]\b.*$/i', '', $v);
        $v = (string) preg_replace('/\s+\d+\.\d+$/', '', $v);
        $v = trim($v, " \t\n\r\0\x0B-/");

        if ($v === '' || !$this->isGenuineColorValue($v)) {
            return null;
        }
        return $v;
    }

    /**
     * Validate and normalize a scraped variant weight against its stated size/pack label.
     * Fixes Amazon single-unit weights on multi-packs (e.g. "3 ounces" for "3 Ounce (Pack of 30)"),
     * gross seller typos (e.g. "1.12 ounces" for "5 Pound"), and bogus tiny weights ("0.01 ounces").
     */
    public function sanitizeVariantWeight(?string $rawWeight, ?string $label = '', ?string $title = ''): ?string
    {
        $raw = trim((string) ($rawWeight ?? ''));
        $label = (string) ($label ?? '');
        $title = (string) ($title ?? '');
        $rawOz = $this->parseWeightToOunces($raw);

        $context = trim($label . ' ' . $title);
        $packCount = 1;
        if (preg_match('/\bPack\s+of\s+(\d+)\b/i', $label, $pm)) {
            $packCount = max(1, (int) $pm[1]);
        } elseif (preg_match('/\b(\d+)\s*-?\s*(?:Pack|Pk)\b/i', $label, $pm)) {
            $packCount = max(1, (int) $pm[1]);
        }

        // Extract stated unit weight from label first; if label has only a count (e.g. #1605 "60 Count (Pack of 1)"),
        // fall back to stated net weight in the variant title (e.g. "15.8 oz").
        $statedUnitOz = $this->parseWeightToOunces($label);
        $expectedTotalOz = $statedUnitOz !== null ? ($statedUnitOz * $packCount) : null;
        if ($expectedTotalOz === null && $title !== '') {
            $titleOz = $this->parseWeightToOunces($title);
            if ($titleOz !== null && $titleOz > 0) {
                $expectedTotalOz = $titleOz;
            }
        }

        if ($expectedTotalOz !== null && $expectedTotalOz > 0) {
            if ($rawOz === null) {
                return $this->formatOuncesHuman($expectedTotalOz);
            }
            // Case 1: Multi-pack where scraped weight equals single-unit weight (±15%)
            if ($packCount > 1 && $statedUnitOz !== null && abs($rawOz - $statedUnitOz) <= max(0.25, $statedUnitOz * 0.15)) {
                return $this->formatOuncesHuman($expectedTotalOz);
            }
            // Case 2: Scraped weight is less than 65% of stated net weight (e.g. 1.12 oz for 5 lb bag, 18.5 lb for 35 lb bag #1626)
            if ($rawOz < $expectedTotalOz * 0.65) {
                return $this->formatOuncesHuman($expectedTotalOz);
            }
        }

        // Case 3: Bogus tiny weight (< 0.1 oz) on physical pet products (e.g. "0.01 ounces" clippers)
        if ($rawOz !== null && $rawOz > 0 && $rawOz < 0.1) {
            return null;
        }

        // Case 4: Bulk pads/poop bags (>= 25 pads or >= 100 bags) reporting < 3 oz (#391, #427, #352)
        if ($rawOz !== null && $rawOz < 3.0 && preg_match('/\b(?:poop\s+bags?|pee\s+pads?|training\s+pads?)\b/i', $context)) {
            if (preg_match('/\b([1-9]\d{2,}|[2-9]\d)\s*-?\s*(?:Count|Ct|Bags?|Pads?|Pack)\b/i', $context)
                || preg_match('/Pack\s+of\s+(?:[1-9]\d{2,}|[2-9]\d)\b/i', $context)) {
                return null;
            }
        }

        return $raw !== '' ? $raw : null;
    }

    /**
     * Validate scraped variant dimensions: reject 1x1x1 / 3x3x3 placeholders, incomplete 2D dimensions
     * on 3D items, and strip conflicting trailing "; <bad weight>" suffixes.
     */
    public function sanitizeVariantDimensions(?string $rawDimensions, ?string $sanitizedWeight = null, string $title = ''): ?string
    {
        $raw = trim((string) ($rawDimensions ?? ''));
        if ($raw === '') {
            return null;
        }

        // Separate trailing "; <weight>" suffix if present
        $dimPart = $raw;
        $weightPart = null;
        if (str_contains($raw, ';')) {
            [$d, $w] = array_map('trim', explode(';', $raw, 2));
            $dimPart = $d;
            $weightPart = $w !== '' ? $w : null;
        }

        // Reject placeholder cubes like "1 x 1 x 1 inches", "1.00 x 1.00 in", "3 x 3 x 3 inches"
        if (preg_match('/^(?:1(?:\.0+)?\s*[x×]\s*1(?:\.0+)?(?:\s*[x×]\s*1(?:\.0+)?)?|3(?:\.0+)?\s*[x×]\s*3(?:\.0+)?\s*[x×]\s*3(?:\.0+)?)\s*(?:inches|in\.?|cm)?$/iu', $dimPart)) {
            return null;
        }

        // Reject incomplete 2D dimensions on non-flat 3D products (cans, food bags, boxes)
        if (preg_match('/^\d+(?:\.\d+)?\s*[x×]\s*\d+(?:\.\d+)?\s*(?:inches|in\.?|cm)?$/iu', $dimPart)) {
            $isFlatProduct = (bool) preg_match('/\b(?:blanket|pad|pads|poop\s+bag|bags|mat|cover|hammock|liner|sheet|wipe|wipes)\b/i', $title);
            if (!$isFlatProduct) {
                return null;
            }
        }

        if ($weightPart !== null && $sanitizedWeight !== null) {
            $dimWtOz = $this->parseWeightToOunces($weightPart);
            $cleanWtOz = $this->parseWeightToOunces($sanitizedWeight);
            if ($dimWtOz !== null && $cleanWtOz !== null && $cleanWtOz > 0 && abs($dimWtOz - $cleanWtOz) / $cleanWtOz > 0.35) {
                return $dimPart;
            }
        } elseif ($weightPart !== null && $sanitizedWeight === null) {
            $dimWtOz = $this->parseWeightToOunces($weightPart);
            if ($dimWtOz !== null && $dimWtOz < 0.1) {
                return $dimPart;
            }
        }

        return $raw;
    }

    protected function parseWeightToOunces(?string $text): ?float
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        if (!preg_match('/(?<!fl\s)(?<!fl\.\s)(?<!fluid\s)(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)\s*(pounds?|lbs?\.?|ounces?|oz\.?|kilograms?|kgs?\.?|grams?|g)(?![a-zA-Z0-9])/i', $text, $m)) {
            return null;
        }
        $val = (float) $m[1];
        $u = strtolower(rtrim($m[2], '.'));
        if (str_starts_with($u, 'lb') || str_starts_with($u, 'pound')) {
            return $val * 16.0;
        }
        if (str_starts_with($u, 'oz') || str_starts_with($u, 'ounce')) {
            return $val;
        }
        if (str_starts_with($u, 'kg') || str_starts_with($u, 'kilogram')) {
            return $val * 35.274;
        }
        return $val / 28.3495;
    }

    protected function formatOuncesHuman(float $ounces): string
    {
        if ($ounces >= 16.0) {
            $lbs = round($ounces / 16.0, 2);
            $lbsStr = rtrim(rtrim(number_format($lbs, 2, '.', ''), '0'), '.');
            return $lbsStr . ($lbs == 1.0 ? ' pound' : ' pounds');
        }
        $oz = round($ounces, 2);
        $ozStr = rtrim(rtrim(number_format($oz, 2, '.', ''), '0'), '.');
        return $ozStr . ($oz == 1.0 ? ' ounce' : ' ounces');
    }

    /**
     * Check whether a string contains at least one recognized color word.
     */
    public function containsColorWord(string $value): bool
    {
        $words = preg_split('/[\s\-\/,]+/', strtolower($value));
        foreach ($words as $w) {
            if (in_array($w, self::BASE_COLOR_WORDS, true)) {
                return true;
            }
        }
        return false;
    }
}
