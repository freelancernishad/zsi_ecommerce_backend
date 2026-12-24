<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;

class AmazonVariantTitleResolver
{
    /**
     * Common connector synonyms that conflict with each other when switching variants.
     */
    private const CONNECTOR_GROUPS = [
        'usb-c' => ['usb-c', 'usb type-c', 'usb type c', 'type-c', 'type c', 'usbc'],
        '3.5mm' => ['3.5mm jack', '3.5 mm jack', '3.5mm aux', '3.5 mm aux', '3.5mm audio jack', '3.5mm', '3.5 mm', 'aux jack', 'aux'],
        'lightning' => ['lightning connector', 'lightning'],
    ];

    /**
     * Known base color words for extracting trailing color tokens from compound options
     * (e.g. "A-Double Layer Beige" -> "Beige").
     */
    private const BASE_COLOR_WORDS = [
        'black', 'white', 'blue', 'red', 'green', 'pink', 'purple', 'yellow', 'orange',
        'gray', 'grey', 'silver', 'gold', 'brown', 'beige', 'navy', 'teal', 'cream',
        'khaki', 'coral', 'rose', 'mint', 'lavender', 'ivory', 'charcoal', 'tan',
        'olive', 'sage', 'burgundy', 'maroon', 'turquoise', 'magenta', 'peach', 'cyan',
        'indigo', 'bronze', 'copper', 'champagne', 'taupe', 'espresso', 'slate',
    ];

    /**
     * Measurement unit families for in-place replacement of conflicting size/count/length/volume tokens.
     */
    private const UNIT_FAMILIES = [
        'length' => 'ft\.?|feet|foot|in\.?|inch|inches|cm|mm|m',
        'volume' => 'fl\.?\s*oz\.?|fluid\s*ounces?|ounces?|oz\.?|ml|milliliters?|liters?|l',
        'weight' => 'lbs?\.?|pounds?|kgs?\.?|kilograms?|grams?|g',
        'count'  => 'count|ct\.?|packs?|pcs?\.?|pieces?|pairs?|rolls?|sheets?|wipes?|tabs?|capsules?',
    ];

    /**
     * Canonical unit equivalence groups so e.g. "5 lb" / "5 lb." satisfies "5 Pound (Pack of 1)"
     * without falsely equating different units like "5 kg" and "5 Pound".
     */
    private const CANONICAL_UNIT_PATTERNS = [
        'lb'    => 'lbs?\.?|pounds?',
        'fl_oz' => 'fl\.?\s*oz\.?|fluid\s*ounces?',
        'oz'    => 'ounces?|oz\.?',
        'kg'    => 'kgs?\.?|kilograms?',
        'g'     => 'grams?|g',
        'ft'    => 'ft\.?|feet|foot',
        'in'    => 'in\.?|inch|inches',
        'cm'    => 'cm',
        'mm'    => 'mm',
        'ml'    => 'ml|milliliters?',
        'l'     => 'liters?|l',
        'count' => 'count|ct\.?',
        'pack'  => 'packs?',
        'pcs'   => 'pcs?\.?|pieces?',
    ];

    /**
     * Strip Amazon's marketing subtitle tail appended after " | " (e.g.
     * "IAMS Proactive Health ..., 5 lb | Real Beef #1 Ingredient, no fillers...")
     * while preserving short "Brand Model | Product Type" titles.
     */
    public function sanitizeAmazonTitle(string $title): string
    {
        $clean = $this->normalizeWhitespace($title);
        if ($clean === '' || !preg_match('/\s+\|\s+/', $clean)) {
            return $clean;
        }

        // Only treat spaced " | " as an Amazon marketing subtitle separator so
        // tight tokens like "Xbox X|S" are never truncated.
        $parts = preg_split('/\s+\|\s+/', $clean, 2);
        $prefix = trim((string) ($parts[0] ?? ''));
        $wordCount = count(array_filter(preg_split('/\s+/', $prefix) ?: []));

        if (mb_strlen($prefix) >= 25 && $wordCount >= 4) {
            return $this->cleanPunctuation($prefix);
        }

        return $clean;
    }

    /**
     * Resolve a clean, variant-specific title.
     *
     * Rules:
     * 1. If a real ASIN-fetched variant title is available and does not conflict with selected options, use it.
     * 2. Otherwise build from parent title:
     *    - Strictly scope sibling replacement to the SAME option dimension (never cross-dimension).
     *    - Strip/replace conflicting measurement-unit, connector, compound-color, and diaper weight tokens.
     *    - Append any missing option values (" - Blue") without duplicating values already in the title.
     *
     * @param  string|null  $fetchedTitle         Title fetched directly from the child ASIN (if any)
     * @param  string       $parentTitle          Parent product title
     * @param  array        $selectedOptions      Selected option values for this variant (indexed by dimension)
     * @param  array        $siblingOptionsByDim  Option-value arrays per dimension
     * @return array{title: string, source: string, replaced_conflict: bool}
     */
    public function resolve(
        ?string $fetchedTitle,
        string $parentTitle,
        array $selectedOptions = [],
        array $siblingOptionsByDim = []
    ): array {
        $cleanFetched = $this->sanitizeAmazonTitle((string) ($fetchedTitle ?? ''));
        $cleanParent = $this->sanitizeAmazonTitle($parentTitle);

        // Preserve dimension indices while filtering placeholders
        $indexedSelected = [];
        $seenLower = [];
        foreach (array_values($selectedOptions) as $idx => $rawOpt) {
            $opt = $this->normalizeWhitespace((string) $rawOpt);
            if ($opt === '' || $this->isPlaceholder($opt)) {
                continue;
            }
            $low = strtolower($opt);
            if (isset($seenLower[$low])) {
                continue;
            }
            $seenLower[$low] = true;
            $indexedSelected[] = ['dim' => $idx, 'value' => $opt];
        }

        $cleanSelected = array_column($indexedSelected, 'value');

        if ($cleanFetched !== '') {
            $cleanFetched = $this->stripRedundantTrailingOptionSuffix($cleanFetched, $cleanSelected);
            $validation = $this->validateVariantTitle($cleanFetched, $selectedOptions, $siblingOptionsByDim, $cleanParent);
            $sameAsParent = strcasecmp($cleanFetched, $cleanParent) === 0;

            // Require ALL selected option values to be reflected (fixes Boean Pink / ERGONOV Pink where Amazon child title omitted "Pink")
            if ($validation['valid'] && $this->containsAllOptions($cleanFetched, $cleanSelected)) {
                return [
                    'title' => $this->cleanPunctuation($cleanFetched),
                    'source' => 'asin',
                    'replaced_conflict' => false,
                ];
            }

            $base = $cleanFetched;
            $source = $sameAsParent ? 'fallback' : 'asin_refined';
        } else {
            $base = $this->stripRedundantTrailingOptionSuffix($cleanParent, $cleanSelected);
            $source = 'fallback';
        }

        if ($base === '') {
            return [
                'title' => implode(' - ', $cleanSelected),
                'source' => 'fallback',
                'replaced_conflict' => false,
            ];
        }

        if (empty($indexedSelected)) {
            return [
                'title' => $this->normalizeWhitespace($base),
                'source' => $source,
                'replaced_conflict' => false,
            ];
        }

        $replacedConflict = false;
        $missingToAppend = [];

        foreach ($indexedSelected as $entry) {
            $dimIdx = $entry['dim'];
            $opt = $entry['value'];

            // Determine siblings ONLY for this option's dimension (never cross-dimension)
            $dimSiblings = $this->resolveDimensionSiblings($opt, $dimIdx, $cleanSelected, $siblingOptionsByDim);

            // Diaper size change: strip stale weight range like "(8-14 lbs)", "(up to 10 lbs)", "(35+ lbs)"
            if ($this->isDiaperSizeToken($opt)) {
                $stripped = $this->stripStaleDiaperWeightRange($base, $opt);
                if ($stripped !== $base) {
                    $base = $stripped;
                    $replacedConflict = true;
                }
            }

            if ($this->titleSatisfiesOption($base, $opt)) {
                // Even if opt is already in base, ensure no conflicting sibling from the SAME dimension remains
                $cleaned = $this->stripRemainingDimensionConflicts($base, $opt, $dimSiblings);
                if ($cleaned !== $base) {
                    $base = $cleaned;
                    $replacedConflict = true;
                }
                continue;
            }

            // 0. Bare numeric count option (e.g. diapers "198", globbles "32"): ONLY replace against "<N> Count"/"<N>ct"
            //    NEVER run generic sibling replacement on bare numbers (prevents "(8-14 lbs)" -> "(8-198 lbs)"!)
            if (preg_match('/^\d{1,4}$/', $opt)) {
                $countReplaced = $this->replaceBareNumericCount($base, $opt);
                if ($countReplaced !== null) {
                    $base = $countReplaced;
                    $replacedConflict = true;
                    continue;
                }
                $missingToAppend[] = $opt . ' Count';
                continue;
            }

            // 0b. Diaper size replacement even if base title has "Size 0" not listed in dimSiblings
            if ($this->isDiaperSizeToken($opt) && preg_match('/\b(Size\s*\d+|Newborn|Preemie)\b/i', $base, $dm)) {
                if (strcasecmp(trim($dm[1]), $opt) !== 0) {
                    $base = (string) preg_replace('/\b(Size\s*\d+|Newborn|Preemie)\b/i', $opt, $base, 1);
                    $replacedConflict = true;
                    continue;
                }
            }

            // 1. Try replacing an exact conflicting sibling from the SAME dimension
            $replaced = $this->replaceConflictingSibling($base, $opt, $dimSiblings);
            if ($replaced !== null) {
                $base = $replaced;
                $replacedConflict = true;
                continue;
            }

            // 2. Try replacing a conflicting connector synonym (e.g. "3.5mm Jack" or "Lightning" -> "USB-C")
            $connectorReplaced = $this->replaceConflictingConnector($base, $opt);
            if ($connectorReplaced !== null) {
                $base = $connectorReplaced;
                $replacedConflict = true;
                continue;
            }

            // 2b. Try replacing a dimension pair (e.g. "2x3" -> "3' X 5' (Rectangular)")
            $dimPairReplaced = $this->replaceConflictingDimensionPair($base, $opt);
            if ($dimPairReplaced !== null) {
                $base = $dimPairReplaced;
                $replacedConflict = true;
                continue;
            }

            // 3. Try replacing a conflicting measurement token in the same unit family
            //    (e.g. "100 Count" -> "300 Count", "5-Pack" -> "Large (Pack of 10)", "6FT" -> "20FT", "40oz" -> "32 Ounces")
            $unitReplaced = $this->replaceConflictingMeasurement($base, $opt, $dimSiblings);
            if ($unitReplaced !== null) {
                $base = $unitReplaced;
                $replacedConflict = true;
                continue;
            }

            // 4. Try replacing a base color word extracted from a same-dimension sibling
            //    (e.g. title has "Beige", sibling is "A-Double Layer Beige", selected is "A-Double Layer Black")
            $colorReplaced = $this->replaceConflictingSiblingColorWord($base, $opt, $dimSiblings);
            if ($colorReplaced !== null) {
                $base = $colorReplaced;
                $replacedConflict = true;
                continue;
            }

            $missingToAppend[] = $opt;
        }

        // Final cleanup pass: remove any lingering conflicting sibling tokens in the same dimension
        // Skip for multi-flavor/bundle options ("Variety", "Assorted", "Bundle", "Combo", "A & B", "A and B")
        // because bundle titles legitimately name multiple sibling flavors.
        foreach ($indexedSelected as $entry) {
            if (preg_match('/\b(?:variety|bundle|assorted|combo|mixed|sampler)\b|\s+(?:and|&|\+|with)\s+/i', $entry['value'])) {
                continue;
            }
            $dimSiblings = $this->resolveDimensionSiblings($entry['value'], $entry['dim'], $cleanSelected, $siblingOptionsByDim);
            $cleaned = $this->stripRemainingDimensionConflicts($base, $entry['value'], $dimSiblings);
            if ($cleaned !== $base) {
                $base = $cleaned;
                $replacedConflict = true;
            }
        }

        if (!empty($missingToAppend)) {
            $dedupedAppend = array_map(function (string $item) use ($base): string {
                if (str_contains($item, ':')) {
                    [$lbl, $val] = array_map('trim', explode(':', $item, 2));
                    if ($val !== '' && $lbl !== '' && $this->titleContainsToken($base, $lbl)) {
                        $item = $val;
                    }
                }
                // If option is "Standard (53\" x 56\")" or "X-Large (59\" x 63\")" and title already has
                // the leading size word ("Standard" / "XL" / "X-Large"), append only the parenthetical dimensions.
                if (preg_match('/^(Standard|Small|Medium|Large|X-?Large|Extra\s+Large|XL)\s+(\([^)]+\))$/i', $item, $szm)) {
                    $szHead = trim($szm[1]);
                    $szMatched = $this->titleContainsToken($base, $szHead)
                        || (preg_match('/^X-?Large|Extra\s+Large$/i', $szHead) && $this->titleContainsToken($base, 'XL'));
                    if ($szMatched) {
                        $item = trim($szm[2]);
                    }
                }
                // Strip placeholder " - Standard" tail when checking/appending
                $item = $this->normalizeWhitespace((string) preg_replace('/\s*-\s*Standard$/i', '', $item));
                // Strip redundant "(Pack of N)" suffix when the title already states the pack/box count
                // (e.g. "6 Boxes" + "16 Ounce (Pack of 6)" -> append "16 Ounce", not "16 Ounce (Pack of 6)")
                if (preg_match('/\(?\s*Pack\s+of\s+(\d+)\s*\)?/i', $item, $pm)) {
                    $packNum = (int) $pm[1];
                    if ($packNum === 1 || $this->titleContainsPackCount($base, $packNum)) {
                        $stripped = $this->normalizeWhitespace((string) preg_replace('/\(?\s*Pack\s+of\s+\d+\s*\)?/i', '', $item));
                        if ($stripped !== '') {
                            $item = $stripped;
                        }
                    }
                }
                // If after stripping "(Pack of 1)" or "- Standard" the title already satisfies $item, skip appending
                if ($item === '' || $this->titleSatisfiesOption($base, $item)) {
                    return '';
                }
                return $item;
            }, $missingToAppend);
            $dedupedAppend = array_values(array_filter($dedupedAppend, fn($x) => $x !== ''));
            if (!empty($dedupedAppend)) {
                $suffix = implode(', ', $dedupedAppend);
                $base = rtrim($base, " \t\n\r\0\x0B-,");
                $base .= ' - ' . $suffix;
            }
        }

        return [
            'title' => $this->cleanPunctuation($this->normalizeWhitespace($base)),
            'source' => $source,
            'replaced_conflict' => $replacedConflict,
        ];
    }

    /**
     * Validate that a variant title does NOT contain a conflicting value of the same option dimension.
     *
     * @return array{valid: bool, conflicts: array<int, string>}
     */
    public function validateVariantTitle(
        string $title,
        array $selectedOptions = [],
        array $siblingOptionsByDim = [],
        string $parentTitle = ''
    ): array {
        $conflicts = [];
        $cleanTitle = $this->normalizeWhitespace($title);
        if ($cleanTitle === '') {
            return ['valid' => false, 'conflicts' => ['empty_title']];
        }

        $indexedSelected = [];
        foreach (array_values($selectedOptions) as $idx => $rawOpt) {
            $opt = $this->normalizeWhitespace((string) $rawOpt);
            if ($opt === '' || $this->isPlaceholder($opt)) {
                continue;
            }
            $indexedSelected[] = ['dim' => $idx, 'value' => $opt];
        }
        $cleanSelected = array_column($indexedSelected, 'value');

        foreach ($indexedSelected as $entry) {
            $opt = $entry['value'];
            $dimSiblings = $this->resolveDimensionSiblings($opt, $entry['dim'], $cleanSelected, $siblingOptionsByDim);

            // 1. Check same-dimension siblings
            foreach ($dimSiblings as $sib) {
                if (mb_strlen($sib) < 2) {
                    continue;
                }
                if ($this->titleContainsToken($cleanTitle, $sib)) {
                    $conflicts[] = "sibling_conflict:{$sib}!=selected:{$opt}";
                }
            }

            // 2. Check connector conflict
            $connConflict = $this->findConflictingConnectorToken($cleanTitle, $opt);
            if ($connConflict !== null && !$this->titleContainsToken($opt, $connConflict)) {
                $conflicts[] = "connector_conflict:{$connConflict}!=selected:{$opt}";
            }

            // 3. Check measurement unit conflict in same family (skip if title already satisfies option via equivalent/multi-pack math like "(4) 4 lb. Bags" = 16 lb)
            if (!$this->titleContainsEquivalentMeasurement($cleanTitle, $opt)) {
                $unitConflict = $this->findConflictingMeasurementToken($cleanTitle, $opt);
                if ($unitConflict !== null) {
                    $conflicts[] = "unit_conflict:{$unitConflict}!=selected:{$opt}";
                }
            }

            // 4. Check stale diaper weight range when diaper size changed from parent title
            if ($this->isDiaperSizeToken($opt) && $parentTitle !== '') {
                $baseSize = $this->extractDiaperSizeToken($parentTitle);
                $selSize = $this->extractDiaperSizeToken($opt);
                if ($baseSize !== null && $selSize !== null && strcasecmp($baseSize, $selSize) !== 0) {
                    if (preg_match('/\(?\s*(?:up\s+to\s+|under\s+|over\s+)?\d+(?:\s*[-–+]\s*\d*)?\s*(?:lbs?|pounds?)\)?/i', $cleanTitle)) {
                        $conflicts[] = "stale_diaper_weight_range:selected:{$opt}";
                    }
                }
            }
        }

        // 5. Check duplicated option tokens like "(Pack of 10) (Pack of 10)"
        if (preg_match('/(\([^)]{2,30}\))(?:\s*,?\s*\1)+/i', $cleanTitle, $dupM)) {
            $conflicts[] = 'duplicated_option_token:' . $dupM[1];
        }

        $conflicts = array_values(array_unique($conflicts));

        return [
            'valid' => empty($conflicts),
            'conflicts' => $conflicts,
        ];
    }

    /**
     * Extract clean option values for a ProductVariant model.
     * Preserves slashes inside single option values (e.g. "Charcoal Black/Blush", "Real Flower/3.38Ounce/1pack")
     * by splitting only on " / " (space-slash-space) or "|".
     */
    public function extractVariantOptionValues(ProductVariant $variant): array
    {
        $vals = [];
        $label = trim((string) ($variant->combination_label ?? ''));
        if ($label !== '' && !$this->isPlaceholder($label)) {
            $parts = preg_split('/\s+\/\s+|\s+\|\s+/', $label);
            foreach ($parts as $part) {
                $part = trim($part);
                if (str_contains($part, ':')) {
                    $part = trim(substr($part, strpos($part, ':') + 1));
                }
                if ($part !== '' && !$this->isPlaceholder($part)) {
                    $vals[] = $part;
                }
            }
        }

        foreach ([(string) ($variant->color ?? ''), (string) ($variant->size ?? '')] as $extra) {
            $extra = trim($extra);
            if ($extra === '' || $this->isPlaceholder($extra)) {
                continue;
            }
            if ($label !== '' && strcasecmp($extra, $label) === 0) {
                continue;
            }
            // Skip if extra is just a slash-joined combination already split above
            if (str_contains($extra, ' / ')) {
                continue;
            }
            $exists = false;
            foreach ($vals as $existing) {
                if (strcasecmp($existing, $extra) === 0) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $vals[] = $extra;
            }
        }

        return $vals;
    }

    /**
     * Extract sibling option arrays per dimension from a Product's variant_options and variants.
     */
    public function extractSiblingOptionsByDimension(Product $product): array
    {
        $dims = [];
        $rawOpts = $product->variant_options;
        if (is_string($rawOpts)) {
            $rawOpts = json_decode($rawOpts, true);
        }
        if (is_array($rawOpts)) {
            foreach ($rawOpts as $opt) {
                if (is_array($opt) && !empty($opt['values']) && is_array($opt['values'])) {
                    $clean = $this->cleanOptionValues(array_map('strval', $opt['values']));
                    if (!empty($clean)) {
                        $dims[] = $clean;
                    }
                }
            }
        }

        if (empty($dims) && $product->relationLoaded('variants')) {
            $flat = [];
            foreach ($product->variants as $v) {
                foreach ($this->extractVariantOptionValues($v) as $val) {
                    $flat[strtolower($val)] = $val;
                }
            }
            if (!empty($flat)) {
                $dims[] = array_values($flat);
            }
        }

        return $dims;
    }

    /**
     * Find the sibling list belonging strictly to the same dimension as $opt.
     */
    protected function resolveDimensionSiblings(string $opt, int $dimIdx, array $cleanSelected, array $siblingOptionsByDim): array
    {
        // First: find the dimension that explicitly contains $opt (most accurate even if placeholder dims were skipped)
        foreach ($siblingOptionsByDim as $dim) {
            if (!is_array($dim)) {
                continue;
            }
            foreach ($dim as $val) {
                if (strcasecmp($this->normalizeWhitespace((string) $val), $opt) === 0) {
                    return $this->collectSiblingValues($cleanSelected, [$dim]);
                }
            }
        }

        // Second: fall back to positional dimension index if valid
        if (isset($siblingOptionsByDim[$dimIdx]) && is_array($siblingOptionsByDim[$dimIdx])) {
            return $this->collectSiblingValues($cleanSelected, [$siblingOptionsByDim[$dimIdx]]);
        }

        return [];
    }

    protected function cleanOptionValues(array $values): array
    {
        $out = [];
        $seen = [];
        foreach ($values as $v) {
            $v = $this->normalizeWhitespace((string) $v);
            if ($v === '' || $this->isPlaceholder($v)) {
                continue;
            }
            $key = strtolower($v);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $v;
            }
        }
        return $out;
    }

    protected function isPlaceholder(string $value): bool
    {
        return in_array(strtolower(trim($value)), [
            'default',
            'default title',
            'default variant',
            'standard',
            'one size',
            'onesize',
            'n/a',
            'none',
        ], true);
    }

    protected function normalizeWhitespace(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    protected function cleanPunctuation(string $text): string
    {
        // Repair legacy corrupted parenthetical pack strings stored in DB:
        // e.g. "(3 Ounce (Pack of 48) of 12)" -> "3 Ounce (Pack of 48)" and "1 Count (Pack of 270) of 15)" -> "270 Count"
        $text = (string) preg_replace('/\(\s*([^()]+?\(Pack\s+of\s+\d+\))\s+of\s+\d+\s*\)/i', '$1', $text);
        $text = (string) preg_replace('/\b1\s+Count\s*\(\s*Pack\s+of\s+(\d+)\s*\)\s+of\s+\d+\s*\)/i', '$1 Count', $text);
        $text = (string) preg_replace('/(\(\s*Pack\s+of\s+\d+\s*\))\s+of\s+\d+\s*\)/i', '$1', $text);
        // Repair redundant parenthetical count repeats like "120 Plant Based Bags (120 Count (Pack of 1))" (#431)
        $text = (string) preg_replace('/\b(\d+)\s+([^()]{2,35}?)\s*\(\s*\1\s+(?:Count|Ct\.?)\s*(?:\(\s*Pack\s+of\s+1\s*\))?\s*\)/i', '$1 $2', $text);
        // Deduplicate repeated parenthetical option tokens like "(Pack of 10) (Pack of 10)"
        $text = (string) preg_replace('/(\([^)]{2,30}\))(?:\s*,?\s*\1)+/i', '$1', $text);
        // Deduplicate repeated trailing " - <seg> - <seg>" or multi-part " - 90 Count - Standard - 90 Count - Standard"
        $text = (string) preg_replace('/(\s-\s[^-]{2,50}(?:\s-\s[^-]{2,50})?)(?:\1)+/i', '$1', $text);
        // Strip contradictory "(Pack of 1)" when a multi-pack token like "4pk" or "2-Pack" is also present
        if (preg_match('/\b([2-9]|\d{2,})\s*-?\s*(?:pk|packs?)\b/i', $text)) {
            $text = (string) preg_replace('/\s*\(\s*Pack\s+of\s+1\s*\)/i', '', $text);
        }
        // Deduplicate immediately repeated size/style words like "Small, Small 20 Count", "Large - Large 7 Count", "XL, X-Large" (#403)
        $text = (string) preg_replace('/\b(Small|Medium|Large|X-Large|XL|Mini|Puppy|Standard)\s*[,–—-]\s*\1\b/i', '$1', $text);
        $text = (string) preg_replace('/\bXL\s*[,–—-]\s*X-Large\b/i', 'X-Large', $text);
        $text = (string) preg_replace('/\s*[-–—]\s*,/', ',', $text);
        $text = (string) preg_replace('/\s*,\s*,\s*/', ', ', $text);
        // Ensure space after comma before letters or digits when preceded by a letter (fixes "Food,15" without touching "1,000")
        $text = (string) preg_replace('/(?<=[A-Za-z]),(?=[A-Za-z0-9])/', ', ', $text);
        $text = (string) preg_replace('/,(?=[A-Za-z])/', ', ', $text);
        $text = (string) preg_replace('/\s+([,;])/', '$1', $text);
        $text = (string) preg_replace('/\(\s*\)/', '', $text);
        $text = (string) preg_replace('/\(\s*\d+\s+Packs?\s+of\s*\)/i', '', $text);
        $text = (string) preg_replace('/\(\s*\d+\s*-\s*lbs?\s*\)/i', '', $text);
        return rtrim($this->normalizeWhitespace($text), " ,;-–—");
    }

    protected function titleContainsToken(string $title, string $token): bool
    {
        $escaped = preg_quote($token, '/');
        return (bool) preg_match('/(?<![a-zA-Z0-9])' . $escaped . '(?![a-zA-Z0-9])/i', $title);
    }

    protected function containsAllOptions(string $title, array $selectedOptions): bool
    {
        foreach ($selectedOptions as $opt) {
            if (mb_strlen($opt) >= 2 && !$this->titleSatisfiesOption($title, $opt)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Check whether $title already represents $opt either verbatim or via an equivalent
     * measurement unit (e.g. "5 lb" / "7 lb." satisfies "5 Pound (Pack of 1)" / "7 Pound (Pack of 1)").
     */
    protected function titleSatisfiesOption(string $title, string $opt): bool
    {
        if ($this->titleContainsToken($title, $opt)) {
            return true;
        }

        // Singular/plural stem match (e.g. "Puppies" satisfies "Puppy")
        $cleanOpt = trim($opt);
        if (preg_match('/^[a-z]{3,}y$/i', $cleanOpt)) {
            if ($this->titleContainsToken($title, substr($cleanOpt, 0, -1) . 'ies')) {
                return true;
            }
        } elseif (preg_match('/^[a-z]{3,}ies$/i', $cleanOpt)) {
            if ($this->titleContainsToken($title, substr($cleanOpt, 0, -3) . 'y')) {
                return true;
            }
        }

        // Handle "Label: Value" options such as "Variety: Chicken and Peanut Butter" or "Bundle: Chicken + Bacon"
        // where the Amazon title already names the prefix or all constituent flavor words.
        if (str_contains($opt, ':')) {
            [$prefixPart, $valuePart] = array_map('trim', explode(':', $opt, 2));
            if ($valuePart !== '' && $this->titleContainsToken($title, $valuePart)) {
                if ($prefixPart === '' || $this->titleContainsToken($title, $prefixPart)) {
                    return true;
                }
            }
            if ($valuePart !== '' && preg_match('/\s*(?:\+|&|\band\b)\s*/i', $valuePart)) {
                $parts = array_values(array_filter(array_map('trim', preg_split('/\s*(?:\+|&|\band\b)\s*/i', $valuePart) ?: [])));
                if (count($parts) >= 2 && collect($parts)->every(fn($p) => $this->titleContainsToken($title, $p))) {
                    return true;
                }
            }
        }

        // Handle "&" vs "and" equivalence + multi-flavor / variety lists in any order
        // (e.g. "Lamb and Oat Meal" satisfies "Lamb & Oat Meal";
        //  "Mint, Original, & Blueberry" satisfies "Original, Blueberry, & Mint Variety Pack")
        if (preg_match('/[,&+]|(?:\band\b)/i', $cleanOpt)) {
            $strippedFlavor = preg_replace('/\b(?:Variety\s+Pack|Variety|Pack|Bundle|Combo|Assorted|Flavor|Recipe|Formula)\b/i', '', $cleanOpt);
            $parts = array_values(array_filter(array_map(
                'trim',
                preg_split('/\s*(?:,|&|\+|\band\b)\s*/i', (string) $strippedFlavor) ?: []
            ), fn($p) => mb_strlen($p) >= 2));
            if (count($parts) >= 2 && collect($parts)->every(fn($p) => $this->titleContainsToken($title, $p))) {
                return true;
            }
        }

        // Strip Amazon seller sort-code prefix on colors (e.g. "D-Black" -> "Black", "B-dark Blue" -> "Dark Blue" #410)
        if (preg_match('/^[A-Z]-([a-zA-Z][\w\s]{1,25})$/', $cleanOpt, $cm)) {
            if ($this->titleContainsToken($title, trim($cm[1]))) {
                return true;
            }
        }

        // "Variety Pack" is satisfied when title already contains "Variety" (#381)
        if (strcasecmp($cleanOpt, 'Variety Pack') === 0 && $this->titleContainsToken($title, 'Variety')) {
            return true;
        }

        // Size + count comma-equivalence: "Large, 7 Count" satisfies "Large 7 Count" (#403)
        if (preg_match('/^(Small|Medium|Large|X-?Large|XL|Mini|Puppy)\s+(\d+\s*(?:Count|Ct\.?|Pack|Packs?))$/i', $cleanOpt, $szc)) {
            if ($this->titleContainsToken($title, trim($szc[1])) && $this->titleSatisfiesOption($title, trim($szc[2]))) {
                return true;
            }
        }

        // Size abbreviation equivalence (e.g. "XL, 5 Count" satisfies "X-Large 5 Count")
        if (preg_match('/^(X-?Large|Extra\s+Large)\s+(.+)$/i', $cleanOpt, $xlm)) {
            if (($this->titleContainsToken($title, 'XL') || $this->titleContainsToken($title, 'X-Large'))
                && $this->titleSatisfiesOption($title, trim($xlm[2]))) {
                return true;
            }
        }

        return $this->titleContainsEquivalentMeasurement($title, $opt);
    }

    protected function titleContainsEquivalentMeasurement(string $title, string $opt): bool
    {
        $working = $this->normalizeWhitespace($opt);
        // Strip placeholder " - Standard" tail (e.g. "90 Count (Pack of 1) - Standard" -> "90 Count (Pack of 1)")
        $working = $this->normalizeWhitespace((string) preg_replace('/\s*-\s*Standard$/i', '', $working));
        // Strip trailing packaging nouns (e.g. "15 lb Bag" -> "15 lb") so "15 lb. Bag" satisfies "15 lb Bag (Pack of 1)"
        $working = $this->normalizeWhitespace((string) preg_replace('/\s+(?:Bags?|Boxes?|Cans?|Pouches?|Canisters?|Jars?|Bottles?|Tubs?|Tubes?|Packs?)$/i', '', $working));

        if ($working === '') {
            return false;
        }

        // Check for "(Pack of N)" or "Pack of N" qualifier
        $requiredPack = null;
        if (preg_match('/\(?\s*Pack\s+of\s+(\d+)\s*\)?/i', $working, $packM)) {
            $packNum = (int) $packM[1];
            if ($packNum > 1) {
                $requiredPack = $packNum;
            }
            $working = $this->normalizeWhitespace((string) preg_replace('/\(?\s*Pack\s+of\s+\d+\s*\)?/i', '', $working));
        }

        // Strip trailing packaging nouns (e.g. "15 lb Bag" -> "15 lb") so "15 lb. Bag" satisfies "15 lb Bag (Pack of 1)"
        $working = $this->normalizeWhitespace((string) preg_replace('/\s+(?:Bags?|Boxes?|Cans?|Pouches?|Canisters?|Jars?|Bottles?|Tubs?|Tubes?|Packs?)$/i', '', $working));

        if ($working === '') {
            return false;
        }

        if ($requiredPack !== null) {
            if (!$this->titleContainsPackCount($title, $requiredPack)) {
                return false;
            }
        }

        foreach (self::CANONICAL_UNIT_PATTERNS as $unitKey => $unitRegex) {
            // Option core must be purely "<number> <unit>" (so compound options like "5 Pound Chicken" are not skipped)
            if (preg_match('/^(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')$/i', $working, $optM)) {
                $optNum = (float) $optM[1];
                $titlePattern = $unitKey === 'oz'
                    ? '/(?<!fl\s)(?<!fl\.\s)(?<!fluid\s)(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i'
                    : '/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i';

                if (preg_match_all($titlePattern, $title, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $m) {
                        if (abs((float) $m[1] - $optNum) <= 0.0001) {
                            return true;
                        }
                    }
                }
                // Check fl_oz <-> oz equivalence (e.g. "16 oz" / "128 oz" satisfies "16 Fl Oz" / "128 Fl Oz" #394)
                if ($unitKey === 'fl_oz') {
                    $ozRe = '/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:ounces?|oz\.?)(?![a-zA-Z0-9])/i';
                    if (preg_match_all($ozRe, $title, $ozM, PREG_SET_ORDER)) {
                        foreach ($ozM as $om) {
                            if (abs((float) $om[1] - $optNum) <= 0.0001) {
                                return true;
                            }
                        }
                    }
                }
                // Check count <-> pack equivalence (e.g. "60-Pack" / "30-Pack" satisfies "60 Count" / "30 Count" #391)
                if ($unitKey === 'count') {
                    $pkRe = '/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:packs?|pk)(?![a-zA-Z0-9])/i';
                    if (preg_match_all($pkRe, $title, $pkM, PREG_SET_ORDER)) {
                        foreach ($pkM as $pm2) {
                            if (abs((float) $pm2[1] - $optNum) <= 0.0001) {
                                return true;
                            }
                        }
                    }
                }
                // Check oz <-> lb equivalence (e.g. "25 oz" == "1.56 Pound", "18 oz" == "1.13 Pound", "30 lb" == "480 Ounce")
                if ($unitKey === 'lb') {
                    $ozPattern = '/(?<!fl\s)(?<!fl\.\s)(?<!fluid\s)(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:ounces?|oz\.?)(?![a-zA-Z0-9])/i';
                    if (preg_match_all($ozPattern, $title, $ozMatches, PREG_SET_ORDER)) {
                        foreach ($ozMatches as $om) {
                            if (abs(((float) $om[1] / 16.0) - $optNum) <= 0.05) {
                                return true;
                            }
                        }
                    }
                } elseif ($unitKey === 'oz') {
                    $lbPattern = '/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:lbs?\.?|pounds?)(?![a-zA-Z0-9])/i';
                    if (preg_match_all($lbPattern, $title, $lbMatches, PREG_SET_ORDER)) {
                        foreach ($lbMatches as $lm) {
                            if (abs(((float) $lm[1] * 16.0) - $optNum) <= 0.5) {
                                return true;
                            }
                        }
                    }
                }
                // Check multi-pack product weight equivalence: e.g. "(4) 4 lb. Bags" or "4 x 4 lb" equals "16 Pound (Pack of 1)"
                if ($requiredPack === null) {
                    $multiPackPattern = '/\(\s*(\d+)\s*\)\s*(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i';
                    if (preg_match($multiPackPattern, $title, $mm)) {
                        $total = (float) $mm[1] * (float) $mm[2];
                        if (abs($total - $optNum) <= 0.01) {
                            return true;
                        }
                    }
                }
                return false;
            }
        }

        return false;
    }

    /**
     * Check whether a title already expresses a multi-pack count (e.g. "Pack of 6",
     * "6-Pack", "6 Boxes", "2 (4 Lb.) Boxes", "6 Bags", "6 Cans").
     */
    protected function titleContainsPackCount(string $title, int $count): bool
    {
        if ($count <= 1) {
            return true;
        }
        $n = (string) $count;
        $containers = 'Packs?|Pk|Count|Ct\.?|Boxes?|Bags?|Cans?|Bottles?|Jars?|Pouches?|Tubes?|Tubs?|Cases?|Cartons?';
        $pattern = '/(?<![a-zA-Z0-9])(?:'
            . 'Pack\s+of\s+' . $n
            . '|' . $n . '[\s-]*(?:' . $containers . ')'
            . '|' . $n . '\s*\([^)]{1,24}\)\s*(?:' . $containers . ')'
            . '|\(\s*' . $n . '\s*\)\s*(?:\d+(?:\.\d+)?\s*[a-zA-Z.]+\s*)?(?:' . $containers . ')?'
            . ')(?![a-zA-Z0-9])/i';
        if ((bool) preg_match($pattern, $title)) {
            return true;
        }
        // Check multiplicative pack notation like "2x12 Pack" or "(2x12)" == 24
        if (preg_match_all('/(?<![a-zA-Z0-9])(\d{1,3})\s*[x×]\s*(\d{1,3})(?![a-zA-Z0-9])/i', $title, $xm, PREG_SET_ORDER)) {
            foreach ($xm as $m) {
                if ((int) $m[1] * (int) $m[2] === $count) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Strip redundant trailing " - <opt1>, <opt2>" suffixes previously appended by older imports
     * when the title prefix already represents those options (e.g. "... 5 lb - 5 Pound (Pack of 1)").
     */
    protected function stripRedundantTrailingOptionSuffix(string $title, array $selectedOptions): string
    {
        if (empty($selectedOptions) || !str_contains($title, ' - ')) {
            return $title;
        }

        $lastDashPos = strrpos($title, ' - ');
        if ($lastDashPos === false) {
            return $title;
        }

        $prefix = trim(substr($title, 0, $lastDashPos));
        $suffix = trim(substr($title, $lastDashPos + 3));
        if ($prefix === '' || $suffix === '') {
            return $title;
        }

        $suffixParts = array_values(array_filter(array_map('trim', explode(',', $suffix)), fn($p) => $p !== ''));
        if (empty($suffixParts)) {
            return $title;
        }

        // Only prune if every part of the trailing suffix looks like one of our selected options
        // (including forms with "(Pack of 1)" or "- Standard" stripped, e.g. #394 "- 16 Fl Oz")
        $selectedLower = [];
        foreach ($selectedOptions as $sel) {
            $low = strtolower($sel);
            $selectedLower[] = $low;
            $stripped = $this->normalizeWhitespace((string) preg_replace('/\s*-\s*standard$/i', '', (string) preg_replace('/\(?\s*pack\s+of\s+1\s*\)?/i', '', $low)));
            if ($stripped !== '') {
                $selectedLower[] = $stripped;
            }
        }
        $selectedLower = array_values(array_unique($selectedLower));
        foreach ($suffixParts as $part) {
            if (!in_array(strtolower($part), $selectedLower, true)) {
                return $title;
            }
        }

        $kept = [];
        foreach ($suffixParts as $part) {
            if (!$this->titleSatisfiesOption($prefix, $part)) {
                $kept[] = $part;
            }
        }

        if (empty($kept)) {
            return $prefix;
        }

        return $prefix . ' - ' . implode(', ', $kept);
    }

    protected function collectSiblingValues(array $selectedOptions, array $siblingOptionsByDim): array
    {
        $selectedLower = array_map('strtolower', $selectedOptions);
        $siblings = [];
        foreach ($siblingOptionsByDim as $dim) {
            if (!is_array($dim)) {
                continue;
            }
            foreach ($dim as $val) {
                $val = $this->normalizeWhitespace((string) $val);
                if ($val === '' || $this->isPlaceholder($val)) {
                    continue;
                }
                if (in_array(strtolower($val), $selectedLower, true)) {
                    continue;
                }
                // Do not treat a substring of a selected option as a conflicting sibling
                // (e.g. selected "Flame Blue" should not conflict with sibling "Blue")
                $isSubstringOfSelected = false;
                foreach ($selectedOptions as $sel) {
                    if ($this->titleContainsToken($sel, $val)) {
                        $isSubstringOfSelected = true;
                        break;
                    }
                }
                if ($isSubstringOfSelected) {
                    continue;
                }
                $siblings[strtolower($val)] = $val;
            }
        }

        // Longest first so multi-word siblings ("3.5mm Jack", "Smoke Gray") replace cleanly
        $list = array_values($siblings);
        usort($list, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return $list;
    }

    protected function replaceConflictingSibling(string $title, string $selectedOpt, array $siblings): ?string
    {
        foreach ($siblings as $sib) {
            if (mb_strlen($sib) < 2) {
                continue;
            }
            // Special multi-word character/model surname protection (e.g. "Buzz Lightyear" -> "Woody", not "Woody Lightyear")
            if (strcasecmp($sib, 'Buzz') === 0 && preg_match('/(?<![a-zA-Z0-9])Buzz\s+Lightyear(?![a-zA-Z0-9])/i', $title)) {
                return preg_replace('/(?<![a-zA-Z0-9])Buzz\s+Lightyear(?![a-zA-Z0-9])/i', $selectedOpt, $title, 1);
            }

            // Handle scent/compound "&" siblings where title omits "& Sweet" (e.g. sibling "Lavender & Sweet Vanilla" vs title "Lavender Vanilla")
            if (str_contains($sib, '&')) {
                $words = array_values(array_filter(preg_split('/[\s&]+/', $sib), fn($w) => mb_strlen($w) >= 3 && !in_array(strtolower($w), ['and', 'sweet', 'with', 'the'], true)));
                if (count($words) >= 2) {
                    $shortPair = preg_quote($words[0], '/') . '\s+' . preg_quote((string) end($words), '/');
                    $pairPattern = '/(?<![a-zA-Z0-9])' . $shortPair . '(?![a-zA-Z0-9])/i';
                    if (preg_match($pairPattern, $title)) {
                        return preg_replace($pairPattern, $selectedOpt, $title, 1);
                    }
                }
            }

            $escaped = preg_quote($sib, '/');
            $pattern = '/(?<![a-zA-Z0-9])' . $escaped . '(?![a-zA-Z0-9])/i';
            if (preg_match($pattern, $title)) {
                return preg_replace($pattern, $selectedOpt, $title, 1);
            }
        }
        return null;
    }

    protected function stripRemainingDimensionConflicts(string $title, string $selectedOpt, array $dimSiblings): string
    {
        foreach ($dimSiblings as $sib) {
            if (mb_strlen($sib) < 2) {
                continue;
            }
            // NEVER strip bare numeric siblings (prevents "(8-14 lbs)" -> "(8- lbs)" and "(2 Packs of 66)" -> "(2 Packs of )")
            if (preg_match('/^\d+$/', $sib)) {
                continue;
            }
            if ($this->titleContainsToken($selectedOpt, $sib)) {
                continue;
            }
            $escaped = preg_quote($sib, '/');
            $pattern = '/(?<![a-zA-Z0-9])' . $escaped . '(?![a-zA-Z0-9])/i';
            if (preg_match($pattern, $title)) {
                $title = (string) preg_replace($pattern, '', $title);
            }
        }

        // Also strip any lingering conflicting measurement tokens in the same unit family
        // (e.g. "40 oz" when "30 Ounces" is selected, "(100 ml)" when "6.96Ounce" is selected, "1344 Wipes" / "50 Ct")
        // Include optional "of <N>" inside parenthetical breakdowns like "(18 Rolls of 15)" so "of 15)" is never orphaned.
        foreach (self::UNIT_FAMILIES as $unitRegex) {
            if (preg_match('/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)\s*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i', $selectedOpt, $selMatch)) {
                $selNum = (float) $selMatch[1];
                $pattern = '/(?:\(\s*)?(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)\s*(?:' . $unitRegex . ')(?![a-zA-Z0-9])(?:\s+of\s+\d+)?(?:\s*\))?/i';
                $title = (string) preg_replace_callback($pattern, function ($m) use ($selNum, $selectedOpt) {
                    $num = (float) $m[1];
                    if (abs($num - $selNum) <= 0.0001) {
                        return $m[0];
                    }
                    // Never strip a token that is part of the selected option itself (e.g. "Pack of 2" inside "100 Count (Pack of 2)")
                    if (stripos($selectedOpt, trim($m[0], '() ')) !== false) {
                        return $m[0];
                    }
                    return '';
                }, $title);
            }
        }

        return $this->cleanPunctuation($title);
    }

    protected function findConflictingConnectorToken(string $title, string $selectedOpt): ?string
    {
        $selectedGroup = null;
        foreach (self::CONNECTOR_GROUPS as $group => $tokens) {
            foreach ($tokens as $tok) {
                if ($this->titleContainsToken($selectedOpt, $tok)) {
                    $selectedGroup = $group;
                    break 2;
                }
            }
        }
        if ($selectedGroup === null) {
            return null;
        }

        foreach (self::CONNECTOR_GROUPS as $group => $tokens) {
            if ($group === $selectedGroup) {
                continue;
            }
            foreach ($tokens as $tok) {
                if ($this->titleContainsToken($title, $tok)) {
                    return $tok;
                }
            }
        }
        return null;
    }

    protected function replaceConflictingConnector(string $title, string $selectedOpt): ?string
    {
        $conflictTok = $this->findConflictingConnectorToken($title, $selectedOpt);
        if ($conflictTok === null) {
            return null;
        }
        $escaped = preg_quote($conflictTok, '/');
        $pattern = '/(?<![a-zA-Z0-9])' . $escaped . '(?![a-zA-Z0-9])/i';
        return preg_replace($pattern, $selectedOpt, $title, 1);
    }

    /**
     * Detect if $selectedOpt expresses a measurement (e.g. "300 Count", "20FT", "32 Ounces", "15 Feet")
     * and the title contains a DIFFERENT numeric value in the same unit family.
     */
    protected function findConflictingMeasurementToken(string $title, string $selectedOpt): ?string
    {
        foreach (self::UNIT_FAMILIES as $unitRegex) {
            if (preg_match('/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i', $selectedOpt, $selMatch)
                || preg_match('/\bPack\s+of\s+(\d+)\b/i', $selectedOpt, $selMatch)) {
                $selNum = (float) $selMatch[1];
                if (preg_match_all('/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i', $title, $titleMatches, PREG_SET_ORDER)) {
                    foreach ($titleMatches as $tm) {
                        $titleNum = (float) $tm[1];
                        if (abs($titleNum - $selNum) > 0.0001 && stripos($selectedOpt, $tm[0]) === false) {
                            return $tm[0];
                        }
                    }
                }
            }
        }
        return null;
    }

    protected function replaceConflictingMeasurement(string $title, string $selectedOpt, array $dimSiblings = []): ?string
    {
        foreach (self::UNIT_FAMILIES as $family => $unitRegex) {
            $selNum = null;
            $selCoreToken = null;
            if (preg_match('/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i', $selectedOpt, $selMatch)) {
                $selNum = (float) $selMatch[1];
                $selCoreToken = $selMatch[0];
            } elseif ($family === 'count' && preg_match('/\bPack\s+of\s+(\d+)\b/i', $selectedOpt, $selMatch)) {
                $selNum = (float) $selMatch[1];
                $selCoreToken = $selMatch[0];
            }
            if ($selNum === null) {
                continue;
            }
            $pattern = '/(?<![a-zA-Z0-9])(\d+(?:\.\d+)?)[\s-]*(?:' . $unitRegex . ')(?![a-zA-Z0-9])/i';
            if (preg_match($pattern, $title, $tm, PREG_OFFSET_CAPTURE)) {
                $titleNum = (float) $tm[1][0];
                if (abs($titleNum - $selNum) > 0.0001) {
                    $matchStr = (string) $tm[0][0];
                    $matchPos = (int) $tm[0][1];
                    $afterMatch = substr($title, $matchPos + strlen($matchStr));

                    // NEVER corrupt parenthetical breakdowns like "(4 Packs of 12)" or "(18 Rolls of 15)"
                    // by replacing only "4 Packs" / "18 Rolls" with "3 Ounce (Pack of 48)"!
                    if (preg_match('/^\s+of\s+\d+\s*\)/i', $afterMatch)) {
                        $breakdownPattern = '/\(\s*' . preg_quote($matchStr, '/') . '\s+of\s+\d+\s*\)/i';
                        if (preg_match($breakdownPattern, $title)) {
                            return preg_replace($breakdownPattern, $selectedOpt, $title, 1);
                        }
                        continue;
                    }

                    // If replacing at the very start of the title and selectedOpt has extra trailing words
                    // (e.g. "20FT without wireless charging" replacing "6FT" in "6FT Power Strip..."),
                    // replace the measurement cleanly in-place and append the extra qualifier at the end.
                    $remainder = trim(str_ireplace((string) $selCoreToken, '', $selectedOpt));
                    if ($matchPos === 0 && $remainder !== '' && mb_strlen($remainder) > 6) {
                        $replaced = preg_replace($pattern, (string) $selCoreToken, $title, 1);
                        return rtrim((string) $replaced, " \t\n\r\0\x0B-,") . ' - ' . $remainder;
                    }
                    return preg_replace($pattern, $selectedOpt, $title, 1);
                }
            }
        }
        return null;
    }

    protected function replaceConflictingDimensionPair(string $title, string $selectedOpt): ?string
    {
        $pairRegex = '/(?<![a-zA-Z0-9])\d+(?:\.\d+)?(?:\'|\'\'|"|\s*(?:ft|in))?\s*[x×]\s*\d+(?:\.\d+)?(?:\'|\'\'|"|\s*(?:ft|in))?(?![a-zA-Z0-9])/iu';
        if (preg_match($pairRegex, $selectedOpt, $selM) && preg_match($pairRegex, $title, $titleM)) {
            if (strcasecmp(trim($selM[0]), trim($titleM[0])) !== 0) {
                return preg_replace($pairRegex, $selectedOpt, $title, 1);
            }
        }
        return null;
    }

    protected function replaceBareNumericCount(string $title, string $selectedCount): ?string
    {
        $pattern = '/(?<![a-zA-Z0-9])(\d{1,4})\s*(Count|Ct)(?![a-zA-Z0-9])/i';
        if (preg_match($pattern, $title, $m)) {
            if ((int) $m[1] !== (int) $selectedCount) {
                $sep = preg_match('/\d\s+[a-z]/i', $m[0]) ? ' ' : '';
                $replaced = (string) preg_replace($pattern, $selectedCount . $sep . $m[2], $title, 1);
                // Strip stale "(2 Packs of 66)" breakdown when count changes
                $replaced = (string) preg_replace('/\s*\(\s*\d+\s+Packs?\s+of\s+\d+\s*\)/i', '', $replaced);
                return $replaced;
            }
            return $title;
        }
        return null;
    }

    protected function replaceConflictingSiblingColorWord(string $title, string $selectedOpt, array $dimSiblings): ?string
    {
        $selectedLower = strtolower($selectedOpt);
        foreach ($dimSiblings as $sib) {
            $words = preg_split('/[\s\-\/,]+/', strtolower($sib));
            foreach (array_reverse($words) as $w) {
                if (in_array($w, self::BASE_COLOR_WORDS, true)) {
                    // Only replace if this base color word is NOT in the selected option
                    if (!$this->titleContainsToken($selectedLower, $w) && $this->titleContainsToken($title, $w)) {
                        $pattern = '/(?<![a-zA-Z0-9])' . preg_quote($w, '/') . '(?![a-zA-Z0-9])/i';
                        return preg_replace($pattern, $selectedOpt, $title, 1);
                    }
                }
            }
        }
        return null;
    }

    protected function isDiaperSizeToken(string $opt): bool
    {
        return (bool) preg_match('/^(?:Size\s*\d+|Newborn|Preemie)$/i', trim($opt));
    }

    protected function extractDiaperSizeToken(string $text): ?string
    {
        if (preg_match('/\b(Size\s*\d+|Newborn|Preemie)\b/i', $text, $m)) {
            return $this->normalizeWhitespace($m[1]);
        }
        return null;
    }

    protected function stripStaleDiaperWeightRange(string $title, string $selectedSize): string
    {
        $baseSize = $this->extractDiaperSizeToken($title);
        if ($baseSize === null || strcasecmp($baseSize, $selectedSize) === 0) {
            return $title;
        }
        // Strip parenthetical weight ranges like "(8-14 lbs)", "(up to 10 lbs)", "(15-34 lbs)", "(35+ lbs)" or bare ", 35+ lbs"
        $title = (string) preg_replace('/\s*\(\s*(?:up\s+to\s+|under\s+|over\s+)?\d+(?:\s*[-–+]\s*\d*)?\s*(?:lbs?|pounds?)\s*\)/i', '', $title);
        $title = (string) preg_replace('/\s*,?\s*\b(?:up\s+to\s+)?\d+\s*(?:[-–]\s*\d+|\+)\s*(?:lbs?|pounds?)\b/i', '', $title);
        return $this->cleanPunctuation($title);
    }
}
