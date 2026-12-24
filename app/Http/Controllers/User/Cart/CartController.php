<?php

namespace App\Http\Controllers\User\Cart;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CartController extends Controller
{
    /**
     * Normalize selected_options into a sorted key-value array, or null when empty.
     */
    private function normalizeSelectedOptions(?array $options): ?array
    {
        if (empty($options)) {
            return null;
        }

        $normalized = [];
        foreach ($options as $key => $value) {
            $k = trim((string) $key);
            $v = is_scalar($value) ? trim((string) $value) : '';
            if ($k !== '' && $v !== '') {
                $normalized[$k] = $v;
            }
        }

        if (empty($normalized)) {
            return null;
        }

        ksort($normalized);
        return $normalized;
    }

    /**
     * Resolve and validate variant_id for a product using explicit variant_id or selected_options.
     */
    private function resolveVariantId(int $productId, ?int $variantId, ?array $selectedOptions): ?int
    {
        if ($variantId !== null) {
            $exists = ProductVariant::where('id', $variantId)
                ->where('product_id', $productId)
                ->exists();
            if (!$exists) {
                throw ValidationException::withMessages([
                    'variant_id' => ['Selected variant does not belong to this product.'],
                ]);
            }
        }

        // Hybrid Resolution: If variant_id is missing but selected_options are provided
        if ($variantId === null && !empty($selectedOptions)) {
            $query = ProductVariant::where('product_id', $productId);

            foreach ($selectedOptions as $key => $value) {
                $k = strtolower($key);
                if (str_contains($k, 'color')) {
                    // Exact (case-insensitive) match: LIKE would let '%'
                    // wildcard-match any variant.
                    $query->whereRaw('LOWER(color) = ?', [strtolower($value)]);
                } elseif (str_contains($k, 'size')) {
                    $query->whereRaw('LOWER(size) = ?', [strtolower($value)]);
                } else {
                    $escaped = addcslashes($value, '\\%_');
                    $query->whereRaw("combination_label LIKE ? ESCAPE '\\'", ['%' . $escaped . '%']);
                }
            }

            $variant = $query->first();
            if ($variant) {
                $variantId = $variant->id;
            }
        }

        return $variantId;
    }

    /**
     * Find an existing cart row for a user matching product, variant, and normalized selected_options.
     */
    private function findExistingCartItem(int $userId, int $productId, ?int $variantId, ?array $normalizedOptions): ?Cart
    {
        if ($variantId !== null) {
            return Cart::where('user_id', $userId)
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->first();
        }

        $candidates = Cart::where('user_id', $userId)
            ->where('product_id', $productId)
            ->whereNull('variant_id')
            ->get();

        foreach ($candidates as $candidate) {
            $candidateOptions = $this->normalizeSelectedOptions(
                is_array($candidate->selected_options) ? $candidate->selected_options : null
            );
            if ($candidateOptions === $normalizedOptions) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Why an item cannot be put in the cart at the desired total quantity,
     * or null when it can. Shared by add / update / sync (M1, M2).
     * Returns: 'unpublished' | 'zero_price' | 'insufficient_stock' | null
     */
    private function purchasableReason(Product $product, ?ProductVariant $variant, int $desiredQty): ?string
    {
        if ($product->status !== 'published') {
            return 'unpublished';
        }

        $unitPrice = $variant
            ? ((float) ($variant->discount_price ?? 0) > 0 ? (float) $variant->discount_price : (float) ($variant->price ?? 0))
            : ((float) ($product->sale_price ?? 0) > 0 ? (float) $product->sale_price : (float) ($product->price ?? 0));
        if ($unitPrice <= 0) {
            return 'zero_price';
        }

        if (!$product->continue_selling && $desiredQty > $this->availableStock($product, $variant)) {
            return 'insufficient_stock';
        }

        return null;
    }

    private function availableStock(Product $product, ?ProductVariant $variant): int
    {
        return $variant
            ? (int) ($variant->available_quantity ?? $variant->stock ?? 0)
            : (int) ($product->stock_quantity ?? 0);
    }

    /**
     * 422 response for add/update when purchasableReason() rejects the item.
     * Cart rejects (never clamps) so it matches checkout, which also refuses
     * draft / zero-price / over-stock lines instead of silently adjusting.
     */
    private function purchasableError(Product $product, ?ProductVariant $variant, int $desiredQty): ?\Illuminate\Http\JsonResponse
    {
        $reason = $this->purchasableReason($product, $variant, $desiredQty);
        if ($reason === null) {
            return null;
        }

        if ($reason === 'insufficient_stock') {
            $stock = max(0, $this->availableStock($product, $variant));
            return response()->json([
                'status' => 'error',
                'message' => $stock > 0
                    ? "Only {$stock} item(s) available in stock."
                    : 'Sorry, this product is currently out of stock.',
                'available_stock' => $stock,
            ], 422);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'This item is currently unavailable for purchase.',
        ], 422);
    }

    /**
     * Attach computed stock availability flags to a cart item.
     */
    private function formatCartItem(Cart $item): Cart
    {
        $availableStock = 0;
        if ($item->variant_id && $item->variant) {
            $availableStock = (int) ($item->variant->available_quantity ?? $item->variant->stock ?? 0);
        } elseif ($item->product) {
            $availableStock = (int) ($item->product->stock_quantity ?? 0);
        }

        $continueSelling = (bool) ($item->product->continue_selling ?? false);
        $item->available_stock = $continueSelling ? null : $availableStock;
        $item->is_out_of_stock = ($availableStock <= 0) && !$continueSelling;
        $item->has_insufficient_stock = ($availableStock < $item->quantity) && !$continueSelling;

        return $item;
    }

    /**
     * Return all formatted cart items for a user after pruning orphaned rows.
     */
    private function getUserFormattedCart(int $userId)
    {
        // Automatically remove cart items where the corresponding product or selected variant has been soft-deleted or permanently deleted
        Cart::where('user_id', $userId)
            ->where(function ($query) {
                $query->whereDoesntHave('product')
                    ->orWhere(function ($variantQuery) {
                        $variantQuery->whereNotNull('variant_id')
                            ->whereDoesntHave('variant');
                    });
            })
            ->delete();

        return Cart::where('user_id', $userId)
            ->with(['product.images', 'product.category.parent.parent.parent', 'variant'])
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn (Cart $item) => $this->formatCartItem($item))
            ->values();
    }

    /**
     * Read-only stock sync for checkout (guest + logged-in).
     * Returns one row per requested line; duplicate product+variant lines
     * are aggregated before judging, matching place-order.
     */
    public function stockCheck(Request $request)
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        $items = $validated['items'];

        // Aggregate duplicate lines so two lines of 3 against stock 5 fail together.
        $aggregateQty = [];
        foreach ($items as $line) {
            $key = $line['product_id'] . ':' . ($line['variant_id'] ?? 0);
            $aggregateQty[$key] = ($aggregateQty[$key] ?? 0) + (int) $line['quantity'];
        }

        $products = Product::whereIn('id', collect($items)->pluck('product_id')->unique())
            ->get()->keyBy('id');
        $variants = ProductVariant::whereIn(
                'id',
                collect($items)->pluck('variant_id')->filter()->unique()
            )->get()->keyBy('id');

        $rows = [];
        foreach ($items as $line) {
            $productId = (int) $line['product_id'];
            $variantId = isset($line['variant_id']) ? (int) $line['variant_id'] : null;
            $key = $productId . ':' . ($variantId ?? 0);
            $product = $products->get($productId);
            $variant = $variantId ? $variants->get($variantId) : null;

            if (!$product || ($variantId && (!$variant || (int) $variant->product_id !== $productId))) {
                $rows[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity' => (int) $line['quantity'],
                    'available_stock' => 0,
                    'is_out_of_stock' => true,
                    'has_insufficient_stock' => true,
                    'is_available' => false,
                    'reason' => 'unavailable',
                ];
                continue;
            }

            $reason = $this->purchasableReason($product, $variant, $aggregateQty[$key]);
            $stock = $this->availableStock($product, $variant);
            $continueSelling = (bool) ($product->continue_selling ?? false);
            if ($reason === 'unpublished' || $reason === 'zero_price') $stock = 0;
            $publicReason = $reason === 'insufficient_stock' ? 'insufficient_stock' : ($reason === null ? null : 'unavailable');
            $rows[] = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => (int) $line['quantity'],
                'available_stock' => $continueSelling ? null : min(max(0, $stock), $aggregateQty[$key]),
                'is_out_of_stock' => !$continueSelling && $stock <= 0,
                'has_insufficient_stock' => !$continueSelling && $stock < $aggregateQty[$key],
                'is_available' => $reason === null,
                'reason' => $publicReason,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => $rows,
        ]);
    }

    public function index()
    {
        $cartItems = $this->getUserFormattedCart((int) Auth::id());

        return response()->json(['status' => 'success', 'data' => $cartItems]);
    }

    public function addToCart(Request $request)
    {
        $request->validate([
            'product_id' => ['required', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            'variant_id' => ['nullable', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'selected_options' => 'nullable|array|max:10',
            'selected_options.*' => 'nullable|string|max:100',
        ]);

        // Just-in-Time (JIT) Supplier Sync on Add to Cart (Amazon, CJ Dropshipping, AliExpress)
        // Only calls API if product sync is stale; also protects variant-level out-of-stock adds.
        try {
            $targetProduct = Product::find($request->product_id);
            $isDropship = $targetProduct && (
                ($targetProduct->is_amazon_product && !empty($targetProduct->amazon_asin)) ||
                ($targetProduct->is_cj_product && !empty($targetProduct->cj_product_id)) ||
                ($targetProduct->is_aliexpress_product && !empty($targetProduct->aliexpress_product_id)) ||
                ($targetProduct->is_walmart_product && !empty($targetProduct->walmart_item_id)) ||
                ($targetProduct->is_alibaba_product && !empty($targetProduct->alibaba_product_id))
            );
            if ($isDropship) {
                $jitRes = app(\App\Services\InventorySyncService::class)->jitSyncProduct($targetProduct->id, 'cart');
                if (!empty($jitRes['synced'])) {
                    $targetProduct->refresh();
                    if ((int) $targetProduct->stock_quantity <= 0 && !$targetProduct->continue_selling) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Sorry, this product is currently out of stock.',
                        ], 422);
                    }
                    if ($request->variant_id) {
                        $refreshedVariant = ProductVariant::find($request->variant_id);
                        if ($refreshedVariant && (int) $refreshedVariant->available_quantity <= 0 && !$targetProduct->continue_selling) {
                            return response()->json([
                                'status' => 'error',
                                'message' => 'Sorry, the selected option is currently out of stock.',
                            ], 422);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Supplier JIT sync on addToCart skipped for #{$request->product_id}: " . $e->getMessage());
        }

        $userId = (int) Auth::id();
        $productId = (int) $request->product_id;
        $normalizedOptions = $this->normalizeSelectedOptions(
            is_array($request->selected_options) ? $request->selected_options : null
        );
        $variantId = $this->resolveVariantId(
            $productId,
            $request->variant_id !== null ? (int) $request->variant_id : null,
            $normalizedOptions
        );

        $product = Product::findOrFail($productId);
        $variant = $variantId !== null ? ProductVariant::find($variantId) : null;

        $cart = $this->findExistingCartItem($userId, $productId, $variantId, $normalizedOptions);
        $desiredQty = (int) ($cart->quantity ?? 0) + (int) $request->quantity;

        if ($error = $this->purchasableError($product, $variant, $desiredQty)) {
            return $error;
        }

        if ($cart) {
            $cart->increment('quantity', (int) $request->quantity);
            if ($normalizedOptions !== null) {
                $cart->update(['selected_options' => $normalizedOptions]);
            }
        } else {
            $cart = Cart::create([
                'user_id' => $userId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'selected_options' => $normalizedOptions,
                'quantity' => (int) $request->quantity,
            ]);
        }

        $freshCart = $cart->fresh(['product.images', 'product.category', 'variant']);

        return response()->json([
            'status' => 'success',
            'message' => 'Product added to cart',
            'data' => $this->formatCartItem($freshCart),
        ]);
    }

    public function syncCart(Request $request)
    {
        $request->validate([
            'items' => 'present|array|max:100',
            'items.*.product_id' => 'required|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            'items.*.selected_options' => 'nullable|array|max:10',
            'items.*.selected_options.*' => 'nullable|string|max:100',
            'sync_id' => 'nullable|string|max:100',
        ]);

        $userId = (int) Auth::id();
        $syncId = trim((string) $request->input('sync_id', ''));

        $result = DB::transaction(function () use ($request, $userId, $syncId) {
            // Idempotency: the same sync_id is applied at most once per user.
            // A retry (lost response, double call) returns the current cart
            // instead of adding the guest quantities a second time.
            if ($syncId !== '') {
                $inserted = DB::table('cart_sync_tokens')->insertOrIgnore([
                    'user_id' => $userId,
                    'token' => $syncId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                if ($inserted === 0) {
                    return ['already_synced' => true, 'skipped' => []];
                }
            }

            // Aggregate duplicate lines inside one payload before applying.
            $lines = [];
            foreach ($request->input('items', []) as $item) {
                $normalizedOptions = $this->normalizeSelectedOptions(
                    isset($item['selected_options']) && is_array($item['selected_options'])
                        ? $item['selected_options']
                        : null
                );
                $key = (int) $item['product_id'] . '|'
                    . (isset($item['variant_id']) && $item['variant_id'] !== null ? (int) $item['variant_id'] : '')
                    . '|' . json_encode($normalizedOptions);
                if (!isset($lines[$key])) {
                    $lines[$key] = [
                        'product_id' => (int) $item['product_id'],
                        'variant_id' => isset($item['variant_id']) && $item['variant_id'] !== null ? (int) $item['variant_id'] : null,
                        'quantity' => 0,
                        'selected_options' => $normalizedOptions,
                    ];
                }
                $lines[$key]['quantity'] = min(
                    (int) config('cart.max_quantity', 1000),
                    $lines[$key]['quantity'] + max(1, (int) $item['quantity'])
                );
            }

            $skipped = [];
            foreach ($lines as $line) {
                $productId = $line['product_id'];
                $product = Product::find($productId);
                if (!$product) {
                    $skipped[] = ['product_id' => $productId, 'variant_id' => $line['variant_id'], 'reason' => 'not_found'];
                    continue;
                }

                $rawVariantId = $line['variant_id'];
                if ($rawVariantId !== null) {
                    $variantExists = ProductVariant::where('id', $rawVariantId)
                        ->where('product_id', $productId)
                        ->exists();
                    if (!$variantExists) {
                        $skipped[] = ['product_id' => $productId, 'variant_id' => $rawVariantId, 'reason' => 'variant_mismatch'];
                        continue;
                    }
                }
                $variantId = $this->resolveVariantId($productId, $rawVariantId, $line['selected_options']);
                $variant = $variantId !== null ? ProductVariant::find($variantId) : null;
                $quantity = $line['quantity'];

                $existing = $this->findExistingCartItem($userId, $productId, $variantId, $line['selected_options']);
                $desiredQty = (int) ($existing->quantity ?? 0) + $quantity;

                // Merge is bulk best-effort: skip draft/zero-price lines and
                // clamp to available stock instead of failing the whole sync.
                $reason = $this->purchasableReason($product, $variant, $desiredQty);
                if ($reason === 'unpublished' || $reason === 'zero_price') {
                    $skipped[] = ['product_id' => $productId, 'variant_id' => $variantId, 'reason' => $reason];
                    continue;
                }
                if ($reason === 'insufficient_stock') {
                    $quantity = max(0, $this->availableStock($product, $variant) - (int) ($existing->quantity ?? 0));
                    if ($quantity === 0) {
                        $skipped[] = ['product_id' => $productId, 'variant_id' => $variantId, 'reason' => 'insufficient_stock'];
                        continue;
                    }
                    $skipped[] = ['product_id' => $productId, 'variant_id' => $variantId, 'reason' => 'quantity_clamped', 'applied_quantity' => $quantity];
                }

                if ($existing) {
                    $existing->increment('quantity', $quantity);
                    if ($line['selected_options'] !== null && empty($existing->selected_options)) {
                        $existing->update(['selected_options' => $line['selected_options']]);
                    }
                } else {
                    Cart::create([
                        'user_id' => $userId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'selected_options' => $line['selected_options'],
                        'quantity' => $quantity,
                    ]);
                }
            }

            return ['already_synced' => false, 'skipped' => $skipped];
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Cart synced successfully',
            'already_synced' => $result['already_synced'],
            'skipped' => $result['skipped'],
            'data' => $this->getUserFormattedCart($userId),
        ]);
    }

    public function updateQuantity(Request $request, $id)
    {
        $request->validate([
            'quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
        ]);

        $cart = Cart::where('user_id', Auth::id())->with(['product', 'variant'])->findOrFail($id);

        if (!$cart->product) {
            return response()->json([
                'status' => 'error',
                'message' => 'This item is currently unavailable for purchase.',
            ], 422);
        }

        if ($error = $this->purchasableError($cart->product, $cart->variant, (int) $request->quantity)) {
            return $error;
        }

        $cart->update(['quantity' => (int) $request->quantity]);

        $freshCart = $cart->fresh(['product.images', 'product.category', 'variant']);

        return response()->json([
            'status' => 'success',
            'message' => 'Cart updated',
            'data' => $this->formatCartItem($freshCart),
        ]);
    }

    public function removeFromCart($id)
    {
        Cart::where('user_id', Auth::id())->findOrFail($id)->delete();
        return response()->json(['status' => 'success', 'message' => 'Item removed from cart']);
    }

    public function clearCart()
    {
        Cart::where('user_id', Auth::id())->delete();
        return response()->json(['status' => 'success', 'message' => 'Cart cleared successfully']);
    }
}
