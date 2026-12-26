<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/** Saves the options of an imported product in place: an option keeps its id, so carts and orders still find it. */
class ImportedVariantWriter
{
    /**
     * @param array<int, array<string, mixed>> $rows option columns; 'generated_sku' => true when id and SKU were only made up from the position
     */
    public static function save(Product $product, array $rows, ?string $idColumn = null): void
    {
        $options = $product->variants()->orderBy('id')->get();
        $matches = [];
        foreach (array_filter([$idColumn, 'sku', 'combination_label']) as $column) {
            foreach ($rows as $i => $row) {
                if (isset($matches[$i]) || (!empty($row['generated_sku']) && $column !== 'combination_label')) {
                    continue;
                }
                $matches[$i] = self::take($options, $column, $row);
            }
        }

        foreach ($rows as $i => $row) {
            $generated = !empty($row['generated_sku']);
            unset($row['generated_sku']);
            $option = $matches[$i] ?? null;
            if (!$option && !$generated) {
                $option = self::findRemoved($product, $row, $idColumn);
                $option?->restore();
            }
            if (!$option) {
                ProductVariant::create(['product_id' => $product->id] + $row);
                continue;
            }
            if ($generated) {
                foreach (array_filter([$idColumn, 'sku']) as $column) {
                    if (filled($option->getAttribute($column))) {
                        unset($row[$column]);
                    }
                }
            }
            if (empty($row['image'])) {
                unset($row['image']);
            }
            $option->update($row + ['discount_price' => null]);
        }

        // What the supplier no longer has: keep it sold out while an order or a cart points to it, else remove it.
        foreach ($options as $gone) {
            if (OrderItem::where('variant_id', $gone->id)->exists() || Cart::where('variant_id', $gone->id)->exists()) {
                $gone->update(['available_quantity' => 0, 'stock' => 0]);
            } else {
                $gone->delete();
            }
        }
    }

    /** Takes the first option with the same value out of the list. */
    private static function take(Collection $options, string $column, array $row): ?ProductVariant
    {
        $wanted = mb_strtolower(trim((string) ($row[$column] ?? '')));
        if ($wanted === '') {
            return null;
        }
        $key = $options->search(fn (ProductVariant $o) => mb_strtolower(trim((string) $o->getAttribute($column))) === $wanted);

        return $key === false ? null : $options->pull($key);
    }

    /** An option that was removed earlier and is back at the supplier. */
    private static function findRemoved(Product $product, array $row, ?string $idColumn): ?ProductVariant
    {
        foreach (array_filter([$idColumn, 'sku']) as $column) {
            if (filled($row[$column] ?? null)) {
                $found = ProductVariant::onlyTrashed()->where('product_id', $product->id)->where($column, $row[$column])->latest('id')->first();
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }
}
