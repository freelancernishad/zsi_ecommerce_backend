<?php
namespace App\Services;
use App\Models\Product;
use Illuminate\Support\Str;
class ProductDuplicateGuard {
    public static function normalizeName(?string $name): string {
        $name = Str::lower(trim((string) $name));
        $name = preg_replace('/[^a-z0-9]+/', ' ', $name) ?? '';
        return trim(preg_replace('/\s+/', ' ', $name) ?? '');
    }
    public static function findPossibleDuplicate(string $name, ?string $ownIdColumn = null, $ownIdValue = null): ?Product {
        $normalized = self::normalizeName($name);
        if ($normalized === '') return null;
        $baseSlug = Str::limit(Str::slug($name), 120, '');
        // Portable (MySQL/MariaDB/SQLite): candidate fetch by slug prefix / first word, compare in PHP.
        $firstWord = explode(' ', $normalized)[0] ?? '';
        $candidates = Product::query()
            ->where(function ($q) use ($baseSlug, $firstWord) {
                if ($baseSlug !== '') $q->where('slug', $baseSlug)->orWhere('slug', 'like', $baseSlug . '-%');
                if ($firstWord !== '') $q->orWhere('name', 'like', '%' . $firstWord . '%');
            })
            ->when($ownIdColumn && $ownIdValue !== null && $ownIdValue !== '',
                fn ($q) => $q->where(fn ($qq) => $qq->whereNull($ownIdColumn)->orWhere($ownIdColumn, '!=', $ownIdValue)))
            ->orderBy('id')->limit(200)->get();
        foreach ($candidates as $c) {
            if (self::normalizeName($c->name) === $normalized || ($baseSlug !== '' && $c->slug === $baseSlug)) return $c;
        }
        return null;
    }
    public static function assertNotDuplicate(string $name, ?string $col = null, $val = null): void {
        $dup = self::findPossibleDuplicate($name, $col, $val);
        if ($dup) throw new \DomainException("Possible duplicate: \"{$dup->name}\" already exists as product #{$dup->id}. Import skipped - merge into that product or rename this one first.");
    }
    public static function isPlaceholderName(?string $name): bool {
        $name = trim((string) $name);
        return $name === '' || (bool) preg_match('/^(AliExpress Product|Alibaba Product\s*#?|CJ Product|cj-product-|Walmart Item|Amazon Product)\s*\S*$/i', $name);
    }
}
