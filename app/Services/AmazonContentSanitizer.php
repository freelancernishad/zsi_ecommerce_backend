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
        ];

        $cleaned = preg_replace($patterns, '', $html);
        return trim((string) $cleaned);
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
        return $cleaned;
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
