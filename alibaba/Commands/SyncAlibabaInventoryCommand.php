<?php

namespace Alibaba\Commands;

use Alibaba\Services\AlibabaInventoryService;
use App\Models\Product;
use Illuminate\Console\Command;

class SyncAlibabaInventoryCommand extends Command
{
    protected $signature = 'alibaba:sync-inventory {--limit=50}';
    protected $description = 'Sync stock and pricing for Alibaba-linked products';

    public function handle(AlibabaInventoryService $inventoryService): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $products = Product::where('is_alibaba_product', true)
            ->whereNotNull('alibaba_product_id')
            ->supplierSyncOrder('alibaba_synced_at')
            ->take($limit)
            ->get();

        $synced = 0;
        foreach ($products as $product) {
            $product->markSupplierSyncAttempt();
            $res = $inventoryService->syncProduct($product);
            if (!empty($res['synced'])) {
                $synced++;
            }
        }

        $this->info("Synced {$synced}/{$products->count()} Alibaba products.");
        return self::SUCCESS;
    }
}
