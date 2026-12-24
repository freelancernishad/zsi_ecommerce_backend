<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\InventorySyncService;
use App\Services\ProductDescriptionFallback;
use App\Services\ProductDuplicateGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Cleans up catalog data without deleting anything and without touching prices.
 * Dry-run by default; --apply writes an undo file first.
 */
class CatalogCleanupCommand extends Command
{
    private const PARTS = ['removed', 'duplicates', 'names', 'descriptions', 'blog'];

    protected $signature = 'catalog:cleanup
        {--only= : Comma-separated parts: removed, duplicates, names, descriptions, blog (default: all)}
        {--ids= : Extra product ids to hide as removed by the supplier, comma-separated (used by "removed")}
        {--database= : Run on a specific tenant database}
        {--apply : Make the changes (default: only show them)}
        {--undo= : Undo a previous run: the undo file name it printed}';

    protected $description = 'Hide removed and duplicate products, tell same-named products apart, fill empty descriptions, fix placeholder blog SEO (dry-run unless --apply)';

    /** @var array<int, array{table: string, id: int, old: array, new: array}> */
    private array $changes = [];

    public function handle(InventorySyncService $sync): int
    {
        if ($db = trim((string) $this->option('database'))) {
            Config::set('database.connections.mysql.database', $db);
            DB::purge('mysql');
            DB::reconnect('mysql');
        }
        $this->line('Database: ' . DB::connection()->getDatabaseName());

        if ($this->option('undo')) {
            return $this->undo((string) $this->option('undo'));
        }

        $parts = array_filter(array_map('trim', explode(',', (string) $this->option('only')))) ?: self::PARTS;
        if ($unknown = array_diff($parts, self::PARTS)) {
            $this->error('Unknown part: ' . implode(', ', $unknown));
            return self::INVALID;
        }

        $hidden = in_array('removed', $parts, true) ? $this->removed($sync) : [];
        if (in_array('duplicates', $parts, true)) {
            $hidden = array_merge($hidden, $this->duplicates($hidden));
        }
        if (in_array('names', $parts, true)) {
            $this->names($hidden);
        }
        if (in_array('descriptions', $parts, true)) {
            $this->descriptions($hidden);
        }
        if (in_array('blog', $parts, true)) {
            $this->blog();
        }

        if (!$this->option('apply')) {
            $this->info('DRY-RUN: nothing was changed. Add --apply to make these changes.');
            return self::SUCCESS;
        }
        if (!$this->changes) {
            $this->info('Nothing to change.');
            return self::SUCCESS;
        }

        $file = 'catalog-cleanup/' . now()->format('Ymd-His') . '-' . Str::lower(Str::random(4)) . '.json';
        if (!Storage::disk('local')->put($file, json_encode([
            'database' => DB::connection()->getDatabaseName(),
            'changes' => $this->changes,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))) {
            $this->error('Could not write the undo file; nothing was changed.');
            return self::FAILURE;
        }
        DB::transaction(function () {
            foreach ($this->changes as $c) {
                DB::table($c['table'])->where('id', $c['id'])->update($c['new'] + ['updated_at' => now()]);
            }
        });
        $this->info(count($this->changes) . ' row(s) changed. Undo with: php artisan catalog:cleanup --undo=' . basename($file));

        return self::SUCCESS;
    }

    /** Products the supplier no longer has, by the sync log (or by --ids). */
    private function removed(InventorySyncService $sync): array
    {
        $suppliers = ['aliexpress', 'cjdropshipping'];
        $logged = DB::table('inventory_sync_logs')->whereIn('supplier', $suppliers)->where('status', 'error')
            ->distinct()->get(['product_id', 'supplier']);
        $given = array_filter(array_map('intval', explode(',', (string) $this->option('ids'))));

        $found = [];
        foreach ($logged as $row) {
            $product = Product::where('status', 'published')->find($row->product_id);
            if ($product && $sync->hasRepeatedMissingAnswers($product, $row->supplier)) {
                $found[$product->id] = [$product, $row->supplier, 'Supplier repeatedly has no details for this product'];
            }
        }
        foreach (Product::where('status', 'published')->whereIn('id', $given)->get() as $product) {
            $found[$product->id] ??= [$product, $product->import_source ?: 'supplier', 'Checked by hand: not sold by the supplier any more'];
        }

        $this->info(count($found) . ' product(s) to hide: removed by the supplier');
        foreach ($found as [$product, $supplier, $reason]) {
            $this->show($product, $supplier);
            $this->change('products', $product->id, [
                'status' => 'draft',
                'stock_quantity' => 0,
                'supplier_unavailable_at' => now()->toDateTimeString(),
                'supplier_unavailable_supplier' => $supplier,
                'supplier_unavailable_reason' => $reason,
            ]);
            foreach (DB::table('product_variants')->where('product_id', $product->id)->pluck('id') as $variantId) {
                $this->change('product_variants', $variantId, ['stock' => 0, 'available_quantity' => 0]);
            }
        }

        return array_keys($found);
    }

    /**
     * Copies with the same name AND (nearly) the same pictures, whose options
     * the kept product also has. One shared picture is not enough: different
     * colours of a model often share a size chart. The rest is only counted.
     * Status "archived", because the stock sync puts drafts back on sale.
     */
    private function duplicates(array $alreadyHidden): array
    {
        $products = Product::where('status', 'published')->whereNotIn('id', $alreadyHidden)
            ->withCount('variants')->get(['id', 'name', 'import_source', 'price', 'stock_quantity', 'variant_options']);
        $groups = $products->groupBy(fn ($p) => ProductDuplicateGuard::normalizeName($p->name))
            ->filter(fn ($g, $name) => $name !== '' && $g->count() > 1);
        $ids = $groups->flatten(1)->pluck('id');
        $images = DB::table('product_images')->whereIn('product_id', $ids)->get(['product_id', 'image_path'])
            ->groupBy('product_id')->map(fn ($rows) => $rows->map(fn ($r) => $this->imageKey($r->image_path))->filter()->unique()->all());
        $sold = DB::table('order_items')->whereIn('product_id', $ids)->distinct()->pluck('product_id')->flip();

        $hide = [];
        $unsure = 0;
        foreach ($groups as $group) {
            // Keep the copy that has been ordered, is in stock, has the most options, is the oldest.
            $ordered = $group->sort(fn ($a, $b) => [$sold->has($b->id), $b->stock_quantity > 0, $b->variants_count, $a->id]
                <=> [$sold->has($a->id), $a->stock_quantity > 0, $a->variants_count, $b->id]);
            $kept = [];
            foreach ($ordered as $product) {
                $twin = collect($kept)->first(fn ($k) => $this->samePictures($images[$k->id] ?? [], $images[$product->id] ?? [])
                    && !array_diff($this->optionValues($product), $this->optionValues($k)));
                if ($twin && !$sold->has($product->id)) {
                    $hide[$product->id] = [$product, $twin->id];
                    continue;
                }
                $unsure += $kept ? 1 : 0;
                $kept[] = $product;
            }
        }

        $this->info(count($hide) . ' product(s) to hide: copy of another product (same name, pictures and options)');
        foreach ($hide as [$product, $keepId]) {
            $this->show($product, "copy of #{$keepId}");
            $this->change('products', $product->id, ['status' => 'archived']);
        }
        $this->line("{$unsure} more share only the name (other pictures or options, or already ordered) and are left alone.");

        return array_keys($hide);
    }

    /**
     * Different products with one name: add the colour when that tells them
     * apart, else a number. The oldest keeps its name. Links do not change.
     */
    private function names(array $skip): void
    {
        $products = Product::where('status', 'published')->whereNotIn('id', $skip)->orderBy('id')
            ->get(['id', 'name', 'import_source', 'stock_quantity', 'variant_options']);
        $taken = $products->map(fn ($p) => ProductDuplicateGuard::normalizeName($p->name))->flip();
        $groups = $products->groupBy(fn ($p) => ProductDuplicateGuard::normalizeName($p->name))
            ->filter(fn ($g, $name) => $name !== '' && $g->count() > 1);

        $count = 0;
        $this->info($groups->sum(fn ($g) => $g->count() - 1) . ' product(s) to rename: same name as a different product');
        foreach ($groups as $group) {
            $colors = $group->mapWithKeys(fn ($p) => [$p->id => $this->onlyColor($p)]);
            $byColor = $colors->filter()->count() === $group->count() && $colors->unique()->count() === $group->count();
            foreach ($group->values()->slice(1) as $i => $product) {
                $n = $i + 1;
                do {
                    $suffix = $byColor ? " - {$colors[$product->id]}" : " - Style {$n}";
                    $name = rtrim(mb_substr($product->name, 0, 250 - mb_strlen($suffix)), " ,.-") . $suffix;
                    $key = ProductDuplicateGuard::normalizeName($name);
                    $byColor = $byColor && !$taken->has($key);
                    $n++;
                } while ($taken->has($key));
                $taken[$key] = true;
                $this->change('products', $product->id, ['name' => $name]);
                if (++$count <= 12) {
                    $this->line("  #{$product->id} ..." . mb_substr($name, -70));
                }
            }
        }
    }

    /** The colour of a product that comes in exactly one real colour. */
    private function onlyColor(Product $product): ?string
    {
        foreach (is_array($product->variant_options) ? $product->variant_options : [] as $option) {
            $values = array_values((array) ($option['values'] ?? []));
            if (preg_match('/^colou?r$/i', trim((string) ($option['name'] ?? ''))) && count($values) === 1
                && is_string($values[0]) && preg_match('/^[a-z][a-z ]{2,24}$/i', trim($values[0]))
                && !preg_match('/default|picture|pic|show/i', $values[0])) {
                return Str::title(trim($values[0]));
            }
        }
        return null;
    }

    private function descriptions(array $skip): void
    {
        $count = 0;
        Product::where('status', 'published')->whereNotIn('id', $skip)
            ->select(['id', 'name', 'description', 'variant_options', 'import_source', 'stock_quantity'])
            ->chunkById(500, function ($products) use (&$count) {
                foreach ($products as $product) {
                    if (ProductDescriptionFallback::textLength($product->description) >= 30) {
                        continue;
                    }
                    $text = ProductDescriptionFallback::ensure($product->name, $product->description,
                        ProductDescriptionFallback::optionFacts($product->variant_options));
                    $this->change('products', $product->id, ['description' => $text]);
                    if (++$count <= 10) {
                        $this->line("  #{$product->id} " . Str::limit(strip_tags($text), 150));
                    }
                }
            });
        $this->info("{$count} description(s) to fill from the product's own name and options (pictures are kept)");
    }

    private function blog(): void
    {
        if (!Schema::hasTable('blog_posts')) {
            return;
        }
        $posts = DB::table('blog_posts')->where('meta_title', 'SEO Meta Title')
            ->orWhere('meta_description', 'SEO Meta Description')->get();
        $this->info(count($posts) . ' blog post(s) with placeholder SEO text');
        foreach ($posts as $post) {
            $new = [];
            if ($post->meta_title === 'SEO Meta Title') {
                $new['meta_title'] = $post->title;
            }
            if ($post->meta_description === 'SEO Meta Description') {
                $plain = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($post->excerpt ?: $post->content))));
                $new['meta_description'] = Str::limit($plain, 155, '...');
            }
            $this->line("  #{$post->id} " . ($new['meta_title'] ?? $post->meta_title));
            $this->change('blog_posts', $post->id, $new);
        }
    }

    private function undo(string $name): int
    {
        $file = 'catalog-cleanup/' . basename($name);
        $data = json_decode((string) Storage::disk('local')->get($file), true);
        if (!is_array($data) || ($data['database'] ?? null) !== DB::connection()->getDatabaseName()) {
            $this->error('Undo file not found, or it belongs to another database.');
            return self::FAILURE;
        }
        $done = 0;
        $skipped = 0;
        DB::transaction(function () use ($data, &$done, &$skipped) {
            foreach (array_reverse($data['changes']) as $c) {
                $row = DB::table($c['table'])->where('id', $c['id'])->first(array_keys($c['new']));
                // Leave rows that somebody changed after the cleanup.
                foreach ($c['new'] as $column => $value) {
                    if (!$row || (string) $row->{$column} !== (string) $value) {
                        $skipped++;
                        continue 2;
                    }
                }
                DB::table($c['table'])->where('id', $c['id'])->update($c['old'] + ['updated_at' => now()]);
                $done++;
            }
        });
        $this->info("{$done} row(s) put back, {$skipped} left alone because they changed since.");

        return self::SUCCESS;
    }

    private function change(string $table, int $id, array $new): void
    {
        if (!$new) {
            return;
        }
        $old = (array) DB::table($table)->where('id', $id)->first(array_keys($new));
        $this->changes[] = compact('table', 'id', 'old', 'new');
    }

    /** At least 3 of 4 pictures of the smaller gallery are in the other one. */
    private function samePictures(array $a, array $b): bool
    {
        $smaller = min(count($a), count($b));
        return $smaller > 0 && count(array_intersect($a, $b)) / $smaller >= 0.75;
    }

    private function optionValues(Product $product): array
    {
        return collect(is_array($product->variant_options) ? $product->variant_options : [])
            ->flatMap(fn ($o) => (array) ($o['values'] ?? []))->filter(fn ($v) => is_scalar($v))
            ->map(fn ($v) => Str::lower(trim((string) $v)))->unique()->values()->all();
    }

    /** File name of a picture, or null when it is too generic to prove anything ("1.jpg"). */
    private function imageKey(?string $path): ?string
    {
        $name = strtolower(basename((string) parse_url((string) $path, PHP_URL_PATH)));
        return strlen(pathinfo($name, PATHINFO_FILENAME)) >= 12 ? $name : null;
    }

    private function show(Product $product, string $why): void
    {
        $this->line("  #{$product->id} [{$product->import_source}] {$why} | stock {$product->stock_quantity} | " . Str::limit($product->name, 70));
    }
}
