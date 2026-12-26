<?php
namespace App\Services;
use Illuminate\Support\Str;
class ProductDescriptionFallback {
    public static function ensure(string $title, ?string $description, array $facts = []): string {
        $description = HtmlSanitizer::clean((string) $description, $title);
        if (self::textLength($description) >= 30) return $description;
        $title = trim(strip_tags($title));
        $factText = collect($facts)->map(fn ($f) => trim(strip_tags((string) $f)))
            ->filter(fn ($f) => $f !== '' && Str::length($f) <= 120)->unique()->take(8)->implode('. ');
        $fallback = $title !== '' ? $title . '.' : '';
        if ($factText !== '') $fallback .= ' ' . rtrim($factText, '.') . '.';
        $fallback .= ' Please check the product options and images for full details before ordering.';
        // Many supplier descriptions are pictures only: keep them under the text.
        return trim($fallback) . (stripos($description, '<img') !== false ? "\n" . $description : '');
    }

    /** Plain-text length of a description, as a shopper reads it. */
    public static function textLength(?string $description): int {
        $plain = html_entity_decode(strip_tags((string) $description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return Str::length(trim(preg_replace('/\s+/u', ' ', $plain) ?? ''));
    }

    /**
     * "Options to choose from: Color, Size." Only the names: the product page
     * rewrites option values inside a description to the selected one.
     */
    public static function optionFacts($options): array {
        $names = [];
        foreach (is_array($options) ? $options : [] as $opt) {
            $name = trim((string) ($opt['name'] ?? ''));
            if ($name !== '' && Str::length($name) <= 30 && count((array) ($opt['values'] ?? [])) > 1
                && !in_array(strtolower($name), ['title', 'default'], true)) $names[] = $name;
        }
        return $names ? ['Options to choose from: ' . implode(', ', array_slice(array_unique($names), 0, 3))] : [];
    }
}
