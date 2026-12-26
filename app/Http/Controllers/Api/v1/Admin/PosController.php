<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosController extends Controller
{
    /**
     * Search or scan a barcode/SKU to immediately retrieve product variant details.
     */
    public function scanBarcode(Request $request)
    {
        $code = trim($request->input('barcode') ?? $request->input('code') ?? '');

        if (!$code) {
            return response()->json([
                'success' => false,
                'message' => 'Barcode query string is required'
            ], 422);
        }

        // 1. Search in ProductVariant table by sku, barcode or id
        $variant = ProductVariant::with('product')
            ->whereHas('product', function ($pq) {
                $pq->where('status', 'published');
            })
            ->where(function ($q) use ($code) {
                $q->where('sku', $code)
                  ->orWhere('id', $code);
                if (DB::getSchemaBuilder()->hasColumn('product_variants', 'barcode')) {
                    $q->orWhere('barcode', $code);
                }
            })
            ->first();

        if ($variant) {
            return response()->json([
                'success' => true,
                'data' => [
                    'variant_id' => $variant->id,
                    'product_id' => $variant->product_id,
                    'product_name' => $variant->product ? $variant->product->name : 'Product',
                    'combination_label' => $variant->combination_label,
                    'sku' => $variant->sku ?: "VAR-{$variant->id}",
                    'barcode' => isset($variant->barcode) && $variant->barcode ? $variant->barcode : ($variant->sku ?: "BAR-{$variant->id}"),
                    'price' => (float) ($variant->discount_price > 0 ? $variant->discount_price : ($variant->price > 0 ? $variant->price : ($variant->product ? $variant->product->price : 0))),
                    'regular_price' => (float) $variant->price,
                    'available_quantity' => (int) $variant->available_quantity,
                    'image' => $variant->product && $variant->product->thumbnail ? $variant->product->thumbnail : null,
                ]
            ]);
        }

        // 2. Fallback: Search Product table by SKU, barcode or Name (L17 + M17)
        $product = Product::with('variants')
            ->where('status', 'published')
            ->where(function ($q) use ($code) {
                $q->where('sku', $code)
                  ->orWhere('barcode', $code)
                  ->orWhere('name', 'LIKE', "%{$code}%");
            })
            ->first();

        if ($product) {
            $firstVariant = $product->variants->first();
            return response()->json([
                'success' => true,
                'data' => [
                    'variant_id' => $firstVariant ? $firstVariant->id : 0,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'combination_label' => $firstVariant ? $firstVariant->combination_label : null,
                    'sku' => $product->sku ?: "PROD-{$product->id}",
                    'barcode' => $product->barcode ?: ($firstVariant ? ($firstVariant->sku ?: "BAR-{$firstVariant->id}") : "PROD-{$product->id}"),
                    'price' => (float) ($product->sale_price > 0 ? $product->sale_price : $product->price),
                    'regular_price' => (float) $product->price,
                    'available_quantity' => (int) ($firstVariant ? $firstVariant->available_quantity : $product->stock_quantity),
                    'image' => $product->thumbnail ?? null,
                ]
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => "No product or variant found for code '{$code}'"
        ], 404);
    }

    /**
     * Get products & variants list for POS Touch Screen Grid.
     */
    /**
     * Get products & variants list for POS Touch Screen Grid.
     */
    public function getProducts(Request $request)
    {
        $search = trim($request->input('search', ''));
        $categoryId = $request->input('category_id');
        $perPage = (int) $request->input('per_page', 24);
        $page = (int) $request->input('page', 1);

        $getImageUrl = function ($product) {
            if (!$product || !$product->images) return null;
            $primaryImg = collect($product->images)->where('is_primary', 1)->first() 
                        ?? collect($product->images)->first();
            if (!$primaryImg || !$primaryImg->image_path) return null;
            
            $path = $primaryImg->image_path;
            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                return $path;
            }
            return config('app.url') . '/storage/' . ltrim($path, '/');
        };

        if ($search !== '') {
            // SEARCH MODE: Return direct matching variant cards
            $variantQuery = ProductVariant::with(['product.category', 'product.images'])
                ->where(function ($q) use ($search) {
                    $q->where('sku', 'LIKE', "%{$search}%")
                      ->orWhere('combination_label', 'LIKE', "%{$search}%")
                      ->orWhere('id', $search)
                      ->orWhereHas('product', function ($pq) use ($search) {
                          $pq->where('name', 'LIKE', "%{$search}%")
                             ->orWhere('sku', 'LIKE', "%{$search}%");
                      });
                });

            // M17: only published products are sellable at POS.
            $variantQuery->whereHas('product', function ($pq) {
                $pq->where('status', 'published');
            });

            if ($categoryId) {
                $variantQuery->whereHas('product', function ($pq) use ($categoryId) {
                    $pq->where('category_id', $categoryId);
                });
            }

            $variants = $variantQuery->orderBy('id', 'desc')
                ->paginate($perPage, ['*'], 'page', $page);

            $items = [];
            foreach ($variants as $var) {
                $prod = $var->product;
                $prodImg = $getImageUrl($prod);
                $vPrice = (float) ($var->discount_price > 0 ? $var->discount_price : ($var->price > 0 ? $var->price : ($prod ? $prod->price : 0)));
                $vRegPrice = (float) ($var->price > 0 ? $var->price : ($prod ? $prod->price : 0));

                $items[] = [
                    'variant_id' => $var->id,
                    'product_id' => $var->product_id,
                    'product_name' => $prod ? $prod->name : 'Product',
                    'combination_label' => $var->combination_label,
                    'color' => $var->color ?? null,
                    'size' => $var->size ?? null,
                    'sku' => $var->sku ?: "VAR-{$var->id}",
                    'barcode' => isset($var->barcode) && $var->barcode ? $var->barcode : ($var->sku ?: "BAR-{$var->id}"),
                    'price' => $vPrice,
                    'regular_price' => $vRegPrice,
                    'available_quantity' => (int) $var->available_quantity,
                    'image' => $prodImg,
                    'category' => ($prod && $prod->category) ? $prod->category->name : 'Uncategorized',
                    'variants' => [], // Empty so frontend treats it as a single direct variant item!
                ];
            }

            // Also include simple products without variants in POS search (#36)
            $simpleQuery = Product::with(['category', 'images'])
                ->where('status', 'published')
                ->whereDoesntHave('variants')
                ->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                      ->orWhere('sku', 'LIKE', "%{$search}%")
                      ->orWhere('barcode', 'LIKE', "%{$search}%");
                });
            if ($categoryId) {
                $simpleQuery->where('category_id', $categoryId);
            }
            foreach ($simpleQuery->limit($perPage)->get() as $simpleProd) {
                $sPrice = (float) ($simpleProd->sale_price > 0 ? $simpleProd->sale_price : $simpleProd->price);
                $items[] = [
                    'variant_id' => null,
                    'product_id' => $simpleProd->id,
                    'product_name' => $simpleProd->name,
                    'combination_label' => 'Default',
                    'color' => null,
                    'size' => null,
                    'sku' => $simpleProd->sku ?: "PROD-{$simpleProd->id}",
                    'barcode' => $simpleProd->barcode ?: ($simpleProd->sku ?: "BAR-P{$simpleProd->id}"),
                    'price' => $sPrice,
                    'regular_price' => (float) $simpleProd->price,
                    'available_quantity' => (int) $simpleProd->stock_quantity,
                    'image' => $getImageUrl($simpleProd),
                    'category' => $simpleProd->category ? $simpleProd->category->name : 'Uncategorized',
                    'variants' => [],
                ];
            }

            $currentPage = $variants->currentPage();
            $lastPage = $variants->lastPage();
            $perPageVal = $variants->perPage();
            $totalVal = $variants->total();
        } else {
            // BROWSE MODE: Group products by main product
            $query = Product::with(['variants', 'category', 'images'])
                ->where('status', 'published')
                ->withCount('orderItems');

            if ($categoryId) {
                $query->where('category_id', $categoryId);
            }

            $products = $query->orderBy('order_items_count', 'desc')
                ->orderBy('id', 'desc')
                ->paginate($perPage, ['*'], 'page', $page);

            $items = [];
            foreach ($products as $prod) {
                $prodImg = $getImageUrl($prod);

                if ($prod->variants->count() > 0) {
                    $variantsList = [];
                    $totalQty = 0;
                    $minPrice = null;

                    foreach ($prod->variants as $var) {
                        $vPrice = (float) ($var->discount_price > 0 ? $var->discount_price : ($var->price > 0 ? $var->price : $prod->price));
                        $vRegPrice = (float) ($var->price > 0 ? $var->price : $prod->price);
                        $vQty = (int) $var->available_quantity;
                        $totalQty += $vQty;

                        if ($minPrice === null || $vPrice < $minPrice) {
                            $minPrice = $vPrice;
                        }

                        $variantsList[] = [
                            'variant_id' => $var->id,
                            'product_id' => $prod->id,
                            'product_name' => $prod->name,
                            'combination_label' => $var->combination_label,
                            'color' => $var->color ?? null,
                            'size' => $var->size ?? null,
                            'sku' => $var->sku ?: "VAR-{$var->id}",
                            'barcode' => isset($var->barcode) && $var->barcode ? $var->barcode : ($var->sku ?: "BAR-{$var->id}"),
                            'price' => $vPrice,
                            'regular_price' => $vRegPrice,
                            'available_quantity' => $vQty,
                            'image' => $prodImg,
                            'category' => $prod->category ? $prod->category->name : 'Uncategorized',
                        ];
                    }

                    $firstVar = $variantsList[0];

                    $items[] = [
                        'variant_id' => $firstVar['variant_id'],
                        'product_id' => $prod->id,
                        'product_name' => $prod->name,
                        'combination_label' => count($variantsList) === 1 ? $firstVar['combination_label'] : null,
                        'sku' => $prod->sku ?: $firstVar['sku'],
                        'barcode' => $prod->sku ?: $firstVar['barcode'],
                        'price' => $minPrice,
                        'regular_price' => (float) $prod->price,
                        'available_quantity' => $totalQty,
                        'image' => $prodImg,
                        'category' => $prod->category ? $prod->category->name : 'Uncategorized',
                        'variant_options' => $prod->variant_options,
                        'variants' => $variantsList,
                    ];
                } else {
                    $items[] = [
                        'variant_id' => 0,
                        'product_id' => $prod->id,
                        'product_name' => $prod->name,
                        'combination_label' => null,
                        'sku' => $prod->sku ?: "PROD-{$prod->id}",
                        'barcode' => "PROD-{$prod->id}",
                        'price' => (float) ($prod->sale_price > 0 ? $prod->sale_price : $prod->price),
                        'regular_price' => (float) $prod->price,
                        'available_quantity' => (int) $prod->stock_quantity,
                        'image' => $prodImg,
                        'category' => $prod->category ? $prod->category->name : 'Uncategorized',
                        'variants' => [],
                    ];
                }
            }

            $currentPage = $products->currentPage();
            $lastPage = $products->lastPage();
            $perPageVal = $products->perPage();
            $totalVal = $products->total();
        }

        return response()->json([
            'success' => true,
            'data' => $items,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'per_page' => $perPageVal,
            'total' => $totalVal,
            'pagination' => [
                'total' => $totalVal,
                'per_page' => $perPageVal,
                'current_page' => $currentPage,
                'last_page' => $lastPage,
            ],
            'meta' => [
                'total' => $totalVal,
                'per_page' => $perPageVal,
                'current_page' => $currentPage,
                'last_page' => $lastPage,
            ]
        ]);
    }

    /** Tax and total of the cart on the till, before it is paid. Nothing is saved. */
    public function taxPreview(Request $request)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1|max:200',
            'items.*.product_id' => 'required|integer|min:1',
            'items.*.variant_id' => 'nullable|integer|min:0',
            'items.*.price' => 'required|numeric|min:0|max:1000000',
            'items.*.quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            'discount' => 'nullable|numeric|min:0',
        ]);
        $lines = array_map(fn ($i) => ['product_id' => (int) $i['product_id'], 'variant_id' => ($i['variant_id'] ?? 0) ?: null,
            'price' => round((float) $i['price'], 2), 'quantity' => (int) $i['quantity']], $data['items']);
        $subtotal = array_sum(array_map(fn ($l) => round($l['price'] * $l['quantity'], 2), $lines));
        $discount = round((float) ($data['discount'] ?? 0), 2);
        [$tax] = $this->storeTax($lines, $discount);

        return response()->json(['status' => 'success', 'data' => [
            'tax' => $tax['tax'],
            'rate' => $tax['rate'],
            'total' => round(max(0, $subtotal - $discount + $tax['tax']), 2),
        ]]);
    }

    /**
     * A till sale is taxed at the store's own address, by the same rules as every other order.
     *
     * @return array{0: array, 1: ?array} the tax and the store address
     */
    private function storeTax(array $lines, float $discount): array
    {
        $address = \App\Support\StoreAddress::get();

        try {
            $quote = app(\App\Services\OrderTaxService::class)->quote($address ?? [], $lines, $discount);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages([
                'tax' => ['The tax could not be calculated, so nothing was saved. Check the store address in the general settings and try again.'],
            ]);
        }

        // Taxable goods, but no address to tax them at: only fine in a store that has no tax set up.
        if (!$address && $quote['source'] !== 'rules'
            && (config('services.stripe.secret')
                || \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
                || DB::table('taxes')->where('tax_rate', '>', 0)->exists())) {
            throw ValidationException::withMessages([
                'tax' => ['The tax cannot be calculated: enter the store address with city, state, ZIP code and country in the general settings.'],
            ]);
        }

        return [$quote, $address];
    }

    /**
     * Create POS Order & instantly deduct stock.
     */
    public function createOrder(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.variant_id' => 'nullable|integer|min:0',
            'items.*.product_id' => 'required|integer|min:1',
            'items.*.quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            // Legacy field: accepted for backward compatibility, NEVER used for pricing (H5).
            'items.*.unit_price' => 'nullable|numeric|min:0',
            // Per-unit item discount; validated against the server catalog price below (H5).
            'items.*.item_discount' => 'nullable|numeric|min:0',
            // L18: only the methods the POS UI / shift summary know about.
            'payment_method' => 'required|string|in:cash,card,mfs_bkash,mfs_nagad',
            'tendered_amount' => 'nullable|numeric|min:0',
            'change_amount' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            // Accepted from older tills, never used: the server calculates the tax.
            'tax_amount' => 'nullable|numeric|min:0',
            'customer_name' => 'nullable|string',
            'customer_phone' => 'nullable|string',
            'customer_email' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        return DB::transaction(function () use ($validated, $request) {
            $grossSubtotal = 0;      // catalog price x qty, before any discount
            $itemDiscountTotal = 0;  // sum of per-unit item discounts x qty
            $subtotal = 0;           // gross - item discounts (matches POS UI subtotal)
            $itemsToCreate = [];

            foreach ($validated['items'] as $itemData) {
                $qty = (int) $itemData['quantity'];
                $itemDiscount = round((float) ($itemData['item_discount'] ?? 0), 2);

                $variantId = (int) ($itemData['variant_id'] ?? 0);
                $productId = (int) $itemData['product_id'];

                $pName = 'Product #' . $productId;
                $vLabel = null;
                $sku = null;
                $catalogPrice = null;

                if ($variantId > 0) {
                    $variant = ProductVariant::with('product')->lockForUpdate()->find($variantId);
                    if (!$variant || (int) $variant->product_id !== $productId) {
                        throw ValidationException::withMessages([
                            'items' => ["Selected variant #{$variantId} does not belong to product #{$productId}."],
                        ]);
                    }
                    // M17: draft/unpublished products must not be sellable at POS.
                    if (!$variant->product || $variant->product->status !== 'published') {
                        throw ValidationException::withMessages([
                            'items' => ["Product #{$productId} is not available for sale."],
                        ]);
                    }
                    $updated = ProductVariant::where('id', $variant->id)
                        ->where('available_quantity', '>=', $qty)
                        ->decrement('available_quantity', $qty);
                    if (!$updated) {
                        throw ValidationException::withMessages([
                            'items' => ["Insufficient stock for variant '{$variant->combination_label}'."],
                        ]);
                    }
                    Product::refreshStockTotals([$productId]);
                    $pName = $variant->product->name;
                    $vLabel = $variant->combination_label;
                    $sku = $variant->sku;
                    // H5: server catalog price - same rule the POS grid displays.
                    $catalogPrice = (float) ($variant->discount_price > 0
                        ? $variant->discount_price
                        : ($variant->price > 0 ? $variant->price : $variant->product->price));
                } else {
                    $product = Product::lockForUpdate()->find($productId);
                    if (!$product) {
                        throw ValidationException::withMessages([
                            'items' => ["Product #{$productId} not found."],
                        ]);
                    }
                    // M17: draft/unpublished products must not be sellable at POS.
                    if ($product->status !== 'published') {
                        throw ValidationException::withMessages([
                            'items' => ["Product #{$productId} is not available for sale."],
                        ]);
                    }
                    $updated = Product::where('id', $product->id)
                        ->where('stock_quantity', '>=', $qty)
                        ->decrement('stock_quantity', $qty);
                    if (!$updated) {
                        throw ValidationException::withMessages([
                            'items' => ["Insufficient stock for product '{$product->name}'."],
                        ]);
                    }
                    $pName = $product->name;
                    $sku = $product->sku;
                    // H5: server catalog price - same rule the POS grid displays.
                    $catalogPrice = (float) ($product->sale_price > 0 ? $product->sale_price : $product->price);
                }

                if ($itemDiscount > $catalogPrice + 0.005) {
                    throw ValidationException::withMessages([
                        'items' => ["Item discount cannot exceed the price of '{$pName}'."],
                    ]);
                }

                $price = round($catalogPrice - $itemDiscount, 2);
                $lineTotal = round($qty * $price, 2);
                $grossSubtotal += round($qty * $catalogPrice, 2);
                $itemDiscountTotal += round($qty * $itemDiscount, 2);
                $subtotal += $lineTotal;

                $itemsToCreate[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId > 0 ? $variantId : null,
                    'product_name' => $pName,
                    'combination_label' => $vLabel,
                    'sku' => $sku,
                    'quantity' => $qty,
                    'price' => $price,
                    'total' => $lineTotal,
                ];
            }

            if (!is_finite($grossSubtotal) || $grossSubtotal > (float) config('cart.max_total', 100000000)) {
                throw ValidationException::withMessages([
                    'items' => ['Order total exceeds the maximum allowed amount.'],
                ]);
            }

            $discount = round((float) ($validated['discount_amount'] ?? 0), 2);

            // M14: discount can never exceed the (item-discounted) subtotal.
            if ($discount > $subtotal + 0.005) {
                throw ValidationException::withMessages([
                    'discount_amount' => ['Discount cannot exceed the subtotal.'],
                ]);
            }

            // M14 + M22 (RBAC, other part): total discount above 10% of gross
            // needs admin/super_admin.
            $totalDiscount = $itemDiscountTotal + $discount;
            if ($grossSubtotal > 0
                && $totalDiscount > $grossSubtotal * 0.10 + 0.005
                && !Auth::guard('admin')->user()?->hasRole('admin', 'super_admin')) {
                abort(403, 'A discount above 10% requires an admin.');
            }

            [$taxQuote, $storeAddress] = $this->storeTax(array_map(fn ($i) => $i + ['name' => $i['product_name']], $itemsToCreate), $discount);
            $tax = $taxQuote['tax'];
            $total = round(max(0, $subtotal - $discount + $tax), 2);

            // M15 + M16: tendered/change are server rules, never client values.
            if ($validated['payment_method'] === 'cash') {
                $tendered = round((float) ($validated['tendered_amount'] ?? $total), 2);
                if ($tendered < $total - 0.005) {
                    throw ValidationException::withMessages([
                        'tendered_amount' => ['Tendered amount is less than the total.'],
                    ]);
                }
                $change = round($tendered - $total, 2);
            } else {
                // Card/MFS are charged exactly; there is no cash tender or change.
                $tendered = $total;
                $change = 0.0;
            }

            $dateCode = now()->format('Ymd');
            $randomCode = strtoupper(substr(uniqid(), -4));
            $orderNumber = "POS-{$dateCode}-{$randomCode}";
            $receiptNumber = "RCPT-" . rand(100000, 999999);

            // $request->user() is the DEFAULT (web/user) guard: an admin/POS
            // token never resolves there, so this always fell back to 1.
            $cashierId = optional(Auth::guard('admin')->user())->id;
            $targetUserId = null;

            if (!empty($validated['customer_email'])) {
                $matchedUser = \App\Models\User::where('email', $validated['customer_email'])->first();
                if ($matchedUser) {
                    $targetUserId = $matchedUser->id;
                }
            }
            // Walk-in sale: leave user_id null instead of attaching the order
            // to whichever customer shares the cashier's id.

            $order = Order::create([
                'order_number' => $orderNumber,
                'order_type' => 'pos',
                'pos_receipt_number' => $receiptNumber,
                'pos_cashier_id' => $cashierId,
                'user_id' => $targetUserId,
                'original_subtotal' => round($grossSubtotal, 2),
                'subtotal' => round($subtotal, 2),
                'discount' => $discount,
                'tax' => $tax,
                'tax_rate' => $taxQuote['rate'],
                'tax_details' => $taxQuote['details'],
                'shipping_cost' => 0,
                'total' => $total,
                'tendered_amount' => $tendered,
                'change_amount' => $change,
                'status' => 'completed',
                'payment_status' => 'paid',
                // Part 1 flag: stock was already deducted above in this
                // transaction, so OrderStockService::deductOnce() is a no-op
                // and restockOnce() can return it exactly once on cancel.
                'stock_deducted' => true,
                'fulfillment_status' => 'fulfilled',
                'delivery_status' => 'delivered',
                'payment_method' => $validated['payment_method'],
                'payment_method_name' => strtoupper($validated['payment_method']) . ' (POS Terminal)',
                'shipping_first_name' => $validated['customer_name'] ?? 'Walk-in Customer',
                'shipping_phone' => $validated['customer_phone'] ?? 'N/A',
                'shipping_email' => $validated['customer_email'] ?? 'walkin@store.local',
                'shipping_street_address' => 'Over the Counter Sale',
                'shipping_city' => 'In-Store',
                // For the tax report by state.
                'shipping_state' => $storeAddress['state'] ?? null,
                'shipping_country' => $storeAddress['country'] ?? null,
            ]);

            foreach ($itemsToCreate as &$it) {
                $it['order_id'] = $order->id;
                OrderItem::create($it);
            }

            return response()->json([
                'success' => true,
                'message' => 'POS Order created successfully!',
                'data' => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'receipt_number' => $order->pos_receipt_number,
                    'subtotal' => (float) $order->subtotal,
                    'discount' => (float) $order->discount,
                    'tax' => (float) $order->tax,
                    'total' => (float) $order->total,
                    'tendered_amount' => (float) $order->tendered_amount,
                    'change_amount' => (float) $order->change_amount,
                    'payment_method' => $order->payment_method,
                    'customer_name' => $order->shipping_first_name,
                    'customer_phone' => $order->shipping_phone,
                    'customer_email' => $order->shipping_email,
                    'created_at' => $order->created_at->format('Y-m-d H:i:s'),
                    'items' => $itemsToCreate,
                ]
            ]);
        }, 3);
    }

    /**
     * Get Shift/Daily POS Sales Summary for Cashier.
     */
    public function getShiftSummary(Request $request)
    {
        $today = now()->startOfDay();

        $posOrders = Order::where('order_type', 'pos')
            ->where('created_at', '>=', $today)
            ->get();

        $totalSales = $posOrders->sum('total');
        $totalOrders = $posOrders->count();
        $totalCash = $posOrders->where('payment_method', 'cash')->sum('total');
        $totalCard = $posOrders->where('payment_method', 'card')->sum('total');
        $totalMfs = $posOrders->whereIn('payment_method', ['mfs_bkash', 'mfs_nagad', 'bkash', 'nagad', 'mfs'])->sum('total');

        return response()->json([
            'success' => true,
            'data' => [
                'date' => now()->format('Y-m-d'),
                'total_sales' => (float) $totalSales,
                'total_orders' => $totalOrders,
                'cash_total' => (float) $totalCash,
                'card_total' => (float) $totalCard,
                'mfs_total' => (float) $totalMfs,
            ]
        ]);
    }
}
