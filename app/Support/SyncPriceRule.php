<?php

namespace App\Support;

use App\Models\InventorySyncLog;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Price rule of every supplier sync: an option's price is its own supplier cost plus the markup saved on the product.
 * When no markup is saved, it is worked out once from the price and the cost of the same option and then saved.
 */
class SyncPriceRule
{
    /** A price may rise by this much (percent) with a markup that nobody chose; above it an admin has to decide. */
    private const MAX_GUESSED_RISE = 50;

    private bool $guessed = false;
    private bool $save = false;
    private array $held = [];
    private array $salesRemoved = [];

    private function __construct(private Product $product)
    {
    }

    /**
     * @param array<int, array{price: float, effective: float, cost: float}> $options current price and new supplier cost of each option
     */
    public static function start(Product $product, array $options = [], float $newCost = 0.0, bool $changesPrices = true): self
    {
        $rule = new self($product);
        if (!$changesPrices || !empty($product->sync_markup_type) && $product->sync_markup_value !== null) {
            return $rule;
        }

        $price = (float) ($product->price ?? 0);
        $storedCost = (float) ($product->cost_per_item ?? 0);
        $hasSeveral = count($options) > 1;
        $options = array_values(array_filter($options, fn ($o) => $o['price'] > 0 && $o['cost'] > 0));
        if ($options !== []) {
            // The option the product price comes from; with equal prices the dearest one, the others may hold a copied price.
            usort($options, fn ($a, $b) => [abs($a['effective'] - $price) > 0.01, $a['effective'], -$a['cost']]
                <=> [abs($b['effective'] - $price) > 0.01, $b['effective'], -$b['cost']]);
            $price = $options[0]['price'];
            $newCost = $options[0]['cost'];
            // Older syncs stored the cost of the cheapest option, which may be another one than the price.
            $isOtherOption = $hasSeveral && $storedCost > 0 && abs($newCost - $storedCost) > 0.01
                && ($newCost > $storedCost * 1.25 || array_filter($options, fn ($o) => abs($o['cost'] - $storedCost) < 0.01) !== []);
            if ($isOtherOption) {
                $storedCost = $newCost;
            }
        }
        $cost = $storedCost > 0 ? $storedCost : $newCost;
        if ($price <= 0 || $cost <= 0) {
            return $rule;
        }

        [$type, $value] = self::markupBetween($cost, $price);
        $rule->guessed = true;
        // Selling at or below cost was never chosen here, so it is not saved as if it was.
        // The same when no option could be compared: price and cost may belong to different options.
        $rule->save = $value > 0 && !($hasSeveral && $options === []);
        $product->sync_markup_type = $type;
        $product->sync_markup_value = max(0, $value);

        return $rule;
    }

    /** @param array<string, float> $costs new supplier cost by ASIN */
    public static function startForAmazon(Product $product, array $costs, float $newCost, bool $changesPrices = true): self
    {
        $parentAsin = strtoupper(trim((string) $product->amazon_asin));
        $variants = $changesPrices ? $product->variants()->get() : collect();
        $options = $variants->map(function ($variant) use ($costs, $newCost, $parentAsin, $variants) {
            $asin = strtoupper(trim((string) ($variant->amazon_asin ?: $parentAsin)));

            return [
                'price' => (float) $variant->price,
                'effective' => (float) $variant->discount_price > 0 ? (float) $variant->discount_price : (float) $variant->price,
                'cost' => $costs[$asin] ?? ($asin === $parentAsin || $variants->count() === 1 ? $newCost : 0.0),
            ];
        })->all();

        return self::start($product, $options, $newCost, $changesPrices);
    }

    /** @return array{0: string, 1: float} */
    public static function markupBetween(float $cost, float $price): array
    {
        $diff = round($price - $cost, 2);
        $percent = round(($diff / $cost) * 100, 2);
        $isCleanFixed = abs($diff * 2 - round($diff * 2)) < 0.001;   // e.g. 5.00 or 12.50
        $isCleanPercent = abs($percent * 2 - round($percent * 2)) < 0.01;

        return $isCleanFixed && !$isCleanPercent ? ['fixed', $diff] : ['percentage', $percent];
    }

    /**
     * Supplier cost plus the markup. A minus sells below cost on purpose, but one that eats the whole price
     * (e.g. -$5 on a $4 option) is not used: that option sells at cost, never for a cent.
     */
    public static function retailPrice(?string $type, float $value, float $cost): float
    {
        $price = $type === 'fixed' ? $cost + $value : $cost * (1 + $value / 100);
        if ($price <= 0 && $cost > 0) {
            $price = $cost;
        }

        return max(0.01, round($price, 2));
    }

    /**
     * Refuses a newly chosen minus that is as large as the supplier price. A re-sync passes the saved markup and goes on.
     *
     * @param array<int|string, float> $costs
     */
    public static function refuseMinusAbovePrice(string $type, float $value, array $costs, ?Product $saved): void
    {
        $isSaved = $saved && $saved->sync_markup_value !== null
            && ($saved->sync_markup_type === 'fixed') === ($type === 'fixed')
            && abs((float) $saved->sync_markup_value - $value) < 0.005;
        $costs = array_filter($costs, fn ($cost) => $cost > 0);
        if ($value >= 0 || $isSaved || $costs === []) {
            return;
        }
        $lowest = min($costs);
        if ($type === 'fixed' ? $lowest + $value <= 0 : $value <= -100) {
            throw new \Exception(sprintf(
                'The markup of %s is too low: the cheapest option costs $%.2f, so nothing would be left of the price. Choose a smaller minus.',
                $type === 'fixed' ? sprintf('-$%.2f', abs($value)) : round($value, 2) . '%',
                $lowest
            ), 422);
        }
    }

    /** The price to use: the new one, or the old one when the change is only rounding or needs an admin. */
    public function check(float $oldPrice, float $newPrice, float $cost, string $label): float
    {
        if ($oldPrice <= 0 || abs($newPrice - $oldPrice) <= $oldPrice * 0.00006) {
            return $oldPrice > 0 ? $oldPrice : $newPrice;
        }
        // Below the new cost it has to rise, however large the step is.
        if ($this->guessed && $oldPrice >= $cost && $newPrice > $oldPrice * (1 + self::MAX_GUESSED_RISE / 100)) {
            $this->held[] = ['label' => $label, 'price' => $oldPrice, 'suggested_price' => $newPrice, 'cost' => $cost];

            return $oldPrice;
        }

        return $newPrice;
    }

    /** The shop charges the sale price when there is one, so it must not be below the new cost. */
    public function dropSaleBelowCost(Model $item, string $field, float $cost, string $label): void
    {
        $sale = (float) ($item->{$field} ?? 0);
        // A normal price below cost can only come from a markup the owner chose.
        if ($sale > 0 && $cost > 0 && $sale < min($cost, (float) $item->price) - 0.005) {
            $this->salesRemoved[] = ['label' => $label, 'sale_price' => $sale, 'cost' => $cost];
            $item->{$field} = null;
        }
    }

    /** After importing over an existing product: a sale price below the new cost is removed and shown in the sync history. */
    public static function dropSaleAfterImport(Product $product, string $supplier, string $supplierId, ?ProductVariant $option = null, float $optionCost = 0.0): void
    {
        $rule = new self($product);
        if ($option) {
            $rule->dropSaleBelowCost($option, 'discount_price', $optionCost, (string) $option->combination_label);
        } else {
            $rule->dropSaleBelowCost($product, 'sale_price', (float) $product->cost_per_item, 'product');
        }
        $notes = $rule->finish();
        if ($notes !== []) {
            ($option ?? $product)->save();
            self::logImportNotes($product, $supplier, $supplierId, $notes);
        }
    }

    public static function logImportNotes(Product $product, string $supplier, string $supplierId, array $notes): void
    {
        InventorySyncLog::create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'supplier' => $supplier,
            'supplier_id' => $supplierId,
            'status' => 'success',
            'changes_detected' => true,
            'old_stock' => (int) $product->stock_quantity,
            'new_stock' => (int) $product->stock_quantity,
            'old_price' => (float) $product->price,
            'new_price' => (float) $product->price,
            'details' => ['engine' => $supplier . '_import_price_check'] + $notes,
        ]);
    }

    /** Call right before the product is saved. Returns what an admin should look at, for the sync log. */
    public function finish(): array
    {
        if ($this->guessed && (!$this->save || $this->held !== [])) {
            $this->product->sync_markup_type = null;
            $this->product->sync_markup_value = null;
        }
        $notes = array_filter(['price_rise_needs_admin' => $this->held, 'sale_removed_below_cost' => $this->salesRemoved]);
        if ($notes !== []) {
            Log::warning('Supplier sync: a price needs a look', ['product_id' => $this->product->id] + $notes);
        }

        return $notes;
    }
}
