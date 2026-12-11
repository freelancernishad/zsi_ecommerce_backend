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
     * Resolve a clean, variant-specific title.
     *
     * Rules:
     * 1. If a real ASIN-fetched variant title is available and does not conflict with selected options, use it.
     * 2. Otherwise build from parent title:
     *    - Replace conflicting sibling option tokens (e.g. Black -> Yellow, 3.5mm Jack -> USB-C) in place.
     *    - Append any missing option values (" - Blue") without duplicating values already in the title.
     *
     * @param  string|null  $fetchedTitle         Title fetched directly from the child ASIN (if any)
     * @param  string       $parentTitle          Parent product title
     * @param  array        $selectedOptions      Selected option values for this variant (e.g. ['Yellow'] or ['Flame Blue', 'Flex'])
     * @param  array        $siblingOptionsByDim  Optional list of option-value arrays per dimension (e.g. [['Black','White','Yellow'], ['Flex','Flex & Power Adapter']])
     * @return array{title: string, source: string, replaced_conflict: bool}
     */
    public function resolve(
        ?string $fetchedTitle,
        string $parentTitle,
        array $selectedOptions = [],
        array $siblingOptionsByDim = []
    ): array {
        $cleanFetched = $this->normalizeWhitespace((string) ($fetchedTitle ?? ''));
        $cleanParent = $this->normalizeWhitespace($parentTitle);
        $cleanSelected = $this->cleanOptionValues($selectedOptions);

        // If we have a real ASIN-fetched title that is distinct from parent OR already reflects all selected options cleanly
        if ($cleanFetched !== '') {
            $hasConflict = $this->hasConflictingOption($cleanFetched, $cleanSelected, $siblingOptionsByDim);
            $sameAsParent = strcasecmp($cleanFetched, $cleanParent) === 0;

            if (!$hasConflict && (!$sameAsParent || $this->containsAllOptions($cleanFetched, $cleanSelected))) {
                return [
                    'title' => $cleanFetched,
                    'source' => 'asin',
                    'replaced_conflict' => false,
                ];
            }

            // If fetched title has a conflict or is identical to parent and missing option values, refine it
            $base = $cleanFetched;
            $source = $sameAsParent ? 'fallback' : 'asin_refined';
        } else {
            $base = $cleanParent;
            $source = 'fallback';
        }

        if ($base === '') {
            return [
                'title' => implode(' - ', $cleanSelected),
                'source' => 'fallback',
                'replaced_conflict' => false,
            ];
        }

        $replacedConflict = false;
        $missingToAppend = [];

        // Build flat list of sibling values excluding any selected value
        $allSiblings = $this->collectSiblingValues($cleanSelected, $siblingOptionsByDim);

        foreach ($cleanSelected as $optIdx => $opt) {
            if ($this->titleContainsToken($base, $opt)) {
                continue;
            }

            // 1. Try replacing a conflicting sibling from the same dimension first, then any sibling
            $dimSiblings = isset($siblingOptionsByDim[$optIdx]) && is_array($siblingOptionsByDim[$optIdx])
                ? $this->collectSiblingValues($cleanSelected, [$siblingOptionsByDim[$optIdx]])
                : $allSiblings;

            $replaced = $this->replaceConflictingSibling($base, $opt, $dimSiblings);
            if ($replaced !== null) {
                $base = $replaced;
                $replacedConflict = true;
                continue;
            }

            // 2. Try replacing a conflicting connector synonym (e.g. selected "USB-C" vs "3.5mm Jack" in title)
            $connectorReplaced = $this->replaceConflictingConnector($base, $opt);
            if ($connectorReplaced !== null) {
                $base = $connectorReplaced;
                $replacedConflict = true;
                continue;
            }

            // 3. Try replacing from all dimensions if dim-specific didn't match
            if ($dimSiblings !== $allSiblings) {
                $replacedAny = $this->replaceConflictingSibling($base, $opt, $allSiblings);
                if ($replacedAny !== null) {
                    $base = $replacedAny;
                    $replacedConflict = true;
                    continue;
                }
            }

            $missingToAppend[] = $opt;
        }

        if (!empty($missingToAppend)) {
            $suffix = implode(', ', $missingToAppend);
            $base = rtrim($base, " \t\n\r\0\x0B-,");
            $base .= ' - ' . $suffix;
        }

        return [
            'title' => $this->normalizeWhitespace($base),
            'source' => $source,
            'replaced_conflict' => $replacedConflict,
        ];
    }

    /**
     * Extract clean option values for a ProductVariant model.
     */
    public function extractVariantOptionValues(ProductVariant $variant): array
    {
        $vals = [];
        $label = trim((string) ($variant->combination_label ?? ''));
        if ($label !== '' && !$this->isPlaceholder($label)) {
            foreach (preg_split('/\s*[\/|]\s*/', $label) as $part) {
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
            // Skip if color is just the full combination_label already split above
            if ($label !== '' && strcasecmp($extra, $label) === 0) {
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
            'n/a',
            'none',
        ], true);
    }

    protected function normalizeWhitespace(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    protected function titleContainsToken(string $title, string $token): bool
    {
        $escaped = preg_quote($token, '/');
        return (bool) preg_match('/(?<![a-zA-Z0-9])' . $escaped . '(?![a-zA-Z0-9])/i', $title);
    }

    protected function containsAllOptions(string $title, array $selectedOptions): bool
    {
        foreach ($selectedOptions as $opt) {
            if (mb_strlen($opt) >= 2 && !$this->titleContainsToken($title, $opt)) {
                return false;
            }
        }
        return true;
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

    protected function hasConflictingOption(string $title, array $selectedOptions, array $siblingOptionsByDim): bool
    {
        $siblings = $this->collectSiblingValues($selectedOptions, $siblingOptionsByDim);
        foreach ($selectedOptions as $opt) {
            if ($this->titleContainsToken($title, $opt)) {
                continue;
            }
            foreach ($siblings as $sib) {
                if (mb_strlen($sib) >= 2 && $this->titleContainsToken($title, $sib)) {
                    return true;
                }
            }
            if ($this->findConflictingConnectorToken($title, $opt) !== null) {
                return true;
            }
        }
        return false;
    }

    protected function replaceConflictingSibling(string $title, string $selectedOpt, array $siblings): ?string
    {
        foreach ($siblings as $sib) {
            if (mb_strlen($sib) < 2) {
                continue;
            }
            $escaped = preg_quote($sib, '/');
            $pattern = '/(?<![a-zA-Z0-9])' . $escaped . '(?![a-zA-Z0-9])/i';
            if (preg_match($pattern, $title)) {
                return preg_replace($pattern, $selectedOpt, $title, 1);
            }
        }
        return null;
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
}
