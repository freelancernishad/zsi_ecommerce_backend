<?php

namespace App\Console\Commands;

use App\Models\InventorySyncLog;
use App\Models\Product;
use Illuminate\Console\Command;

/** Lists supplier products an earlier sync may have priced or hidden wrongly. It only reads. */
class ReportSuspiciousPricesCommand extends Command
{
    protected $signature = 'products:report-suspicious-prices {--max-markup=100 : List products priced more than this percent above cost} {--database= : Store database; default is the main one}';
    protected $description = 'List supplier products with a suspicious price or status (changes nothing)';

    public function handle(): int
    {
        $database = trim((string) $this->option('database'));
        if ($database !== '' && !in_array($database, \App\Services\TenantDatabaseManager::allowedDatabases(), true)) {
            $this->error("Unknown store database: {$database}");

            return self::FAILURE;
        }

        return \App\Services\TenantDatabaseManager::runInDatabase($database, fn () => $this->report());
    }

    private function report(): int
    {
        $max = max(0.0, (float) $this->option('max-markup'));
        $rows = [];
        Product::with('variants')->whereNotNull('import_source')->chunkById(200, function ($products) use (&$rows, $max) {
            foreach ($products as $product) {
                foreach ($this->reasons($product, $max) as $reason) {
                    $rows[] = [$product->id, mb_substr((string) $product->name, 0, 40), $product->status, $product->price, $product->sale_price, $product->cost_per_item, $reason];
                }
            }
        });
        $rows === []
            ? $this->info('Nothing suspicious found.')
            : $this->table(['ID', 'Name', 'Status', 'Price', 'Sale', 'Cost', 'Look at'], $rows);

        return self::SUCCESS;
    }

    private function reasons(Product $product, float $max): array
    {
        $cost = (float) $product->cost_per_item;
        $price = (float) $product->price;
        $reasons = [];
        if ($cost > 0 && $price > $cost * (1 + $max / 100)) {
            $reasons[] = 'price ' . round(($price / $cost - 1) * 100) . '% above cost';
        }
        if ($cost > 0 && $price > 0 && $price < $cost) {
            $reasons[] = 'price below cost';
        }
        if ($cost > 0 && (float) $product->sale_price > 0 && (float) $product->sale_price < $cost) {
            $reasons[] = 'sale price below cost';
        }
        foreach ($product->variants as $variant) {
            if ((float) $variant->discount_price > 0 && $cost > 0 && (float) $variant->discount_price < $cost) {
                $reasons[] = "sale price of option {$variant->combination_label} below the product cost";
            }
        }
        if ($product->sync_markup_type === null || $product->sync_markup_value === null) {
            $reasons[] = 'no saved markup, the next sync works it out';
        }
        if ($product->status === 'draft' && (int) $product->stock_quantity > 0 && empty($product->sync_hidden_at)) {
            // Products hidden before the "hidden by the sync" stamp existed are not published again by themselves.
            $details = InventorySyncLog::where('product_id', $product->id)->latest('id')->limit(20)->pluck('details')
                ->first(fn ($d) => is_array($d) && ($d['old_status'] ?? null) !== ($d['new_status'] ?? null));
            if (($details['new_status'] ?? null) === 'draft') {
                $reasons[] = 'hidden by an earlier sync, in stock again';
            }
        }

        return $reasons;
    }
}
