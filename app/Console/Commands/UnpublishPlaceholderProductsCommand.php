<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Console\Command;

class UnpublishPlaceholderProductsCommand extends Command
{
    protected $signature = 'products:unpublish-placeholders {--apply : Actually mark matching products unavailable (default dry-run)}';

    protected $description = 'Mark published placeholder-named dropship products as supplier-unavailable (dry-run unless --apply)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $query = Product::where('status', 'published')
            ->where(function ($q) {
                $q->where('name', 'like', 'AliExpress Product %')
                    ->orWhere('name', 'like', 'Alibaba Product%')
                    ->orWhere('name', 'like', 'CJ Product%')
                    ->orWhere('name', 'like', 'Walmart Item%')
                    ->orWhere('name', 'like', 'Amazon Product%');
            });

        $count = (clone $query)->count();
        $this->info(($apply ? 'Marking unavailable' : 'DRY-RUN: would mark unavailable') . " {$count} published placeholder product(s).");

        if (!$apply) {
            $query->orderBy('id')->limit(25)->get(['id', 'name', 'import_source', 'stock_quantity'])
                ->each(fn ($p) => $this->line("#{$p->id} [{$p->import_source}] stock={$p->stock_quantity} {$p->name}"));
            return self::SUCCESS;
        }

        $processed = 0;
        $cleanedImages = 0;

        $query->chunkById(200, function ($products) use (&$processed, &$cleanedImages) {
            foreach ($products as $product) {
                $supplier = $product->import_source ?: 'aliexpress';
                $product->markSupplierUnavailable($supplier, 'Placeholder import data; supplier product removed');
                $processed++;

                // Remove Unsplash placeholder images only if a real image exists on the product.
                $hasRealImage = ProductImage::where('product_id', $product->id)
                    ->where('image_path', 'not like', '%images.unsplash.com%')
                    ->exists();

                if ($hasRealImage) {
                    $cleanedImages += ProductImage::where('product_id', $product->id)
                        ->where('image_path', 'like', '%images.unsplash.com%')
                        ->delete();
                }
            }
        });

        $this->info("Done. Marked {$processed} product(s) unavailable and removed {$cleanedImages} placeholder image(s).");
        return self::SUCCESS;
    }
}
