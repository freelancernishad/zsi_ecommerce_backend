<?php
namespace App\Console\Commands;
use App\Models\Product;
use App\Models\SiteSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
class RepriceBelowCostProductsCommand extends Command {
    protected $signature = 'products:reprice-below-cost {--margin= : Percentage margin (default DB default_markup_percent, else 20)} {--include-saved-markup : Also change products with a saved markup; this replaces the saved markup} {--apply : Actually write prices (default dry-run)}';
    protected $description = 'Reprice products priced at or below cost (dry-run unless --apply)';
    public function handle(): int {
        $margin = $this->option('margin');
        if (!is_numeric($margin) || (float) $margin <= 0) {
            $db = SiteSetting::getValue('default_markup_percent', 20);
            $margin = is_numeric($db) && (float) $db > 0 ? (float) $db : 20.0;
        }
        $margin = (float) $margin; $apply = (bool) $this->option('apply');
        $query = Product::with('variants')->where('cost_per_item','>',0)->where('price','>',0)->whereColumn('price','<=','cost_per_item');
        // A saved markup, also 0 or below, is the owner's choice: leave those prices alone unless asked.
        $all = (bool) $this->option('include-saved-markup');
        if (!$all) {
            $kept = (clone $query)->whereNotNull('sync_markup_value')->count();
            $query->whereNull('sync_markup_value');
            if ($kept) $this->info("Left alone: {$kept} product(s) with a saved markup.");
        }
        $count = (clone $query)->count();
        $this->info(($apply ? 'Repricing' : 'DRY-RUN: would reprice') . " {$count} product(s) at +{$margin}% over cost.");
        // The storefront charges sale_price when it is set, so a sale at or below cost also loses money.
        $badSales = Product::where('cost_per_item','>',0)->where('sale_price','>',0)->whereColumn('sale_price','<=','cost_per_item')->when(!$all, fn ($q) => $q->whereNull('sync_markup_value'));
        $this->info(($apply ? 'Removing' : 'DRY-RUN: would remove') . ' ' . (clone $badSales)->count() . ' sale price(s) at or below cost.');
        if (!$apply) {
            (clone $badSales)->orderBy('id')->limit(20)->get(['id','sale_price','cost_per_item'])
                ->each(fn ($p) => $this->line("#{$p->id} sale {$p->sale_price} cost {$p->cost_per_item} -> sale removed"));
            $query->orderBy('id')->limit(20)->get(['id','price','cost_per_item'])
                ->each(fn ($p) => $this->line("#{$p->id} price {$p->price} cost {$p->cost_per_item} -> " . round((float)$p->cost_per_item*(1+$margin/100),2)));
            return self::SUCCESS;
        }
        (clone $badSales)->update(['sale_price' => null]);
        $query->chunkById(200, function ($products) use ($margin) {
            foreach ($products as $product) {
                DB::transaction(function () use ($product, $margin) {
                    $oldPrice = (float) $product->price;
                    $newPrice = round((float) $product->cost_per_item * (1 + $margin/100), 2);
                    $ratio = $oldPrice > 0 ? $newPrice / $oldPrice : 1.0;
                    foreach ($product->variants as $variant) {
                        if ((float) $variant->price > 0) $variant->update(['price' => round((float)$variant->price*$ratio,2)]);
                    }
                    $product->update(['price'=>$newPrice,'original_price'=>max((float)($product->original_price ?? 0),$newPrice),'sync_markup_type'=>'percentage','sync_markup_value'=>$margin]);
                });
            }
        });
        $this->info('Done. Re-run without --apply to confirm 0 remaining.');
        return self::SUCCESS;
    }
}
