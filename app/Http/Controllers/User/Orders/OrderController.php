<?php

namespace App\Http\Controllers\User\Orders;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    /**
     * Scope an order query to orders belonging to the authenticated user by user_id or email.
     */
    private function scopeOrdersToUser($query, $user, bool $includeGuestNull = false): void
    {
        $hasVerifiedEmail = method_exists($user, 'hasVerifiedEmail')
            ? $user->hasVerifiedEmail()
            : !is_null($user->email_verified_at ?? null);
        $userEmail = $hasVerifiedEmail ? strtolower(trim((string) ($user->email ?? ''))) : '';

        $query->where(function ($q) use ($user, $userEmail, $includeGuestNull) {
            $q->where('user_id', $user->id);

            if ($userEmail !== '') {
                $q->orWhereRaw('LOWER(TRIM(shipping_email)) = ?', [$userEmail]);
            }

            if ($includeGuestNull) {
                $q->orWhereNull('user_id');
            }
        });
    }

    public function index()
    {
        $user = auth('api')->user() ?? Auth::user();
        if (!$user) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        $query = Order::query();
        $this->scopeOrdersToUser($query, $user);

        // Exclude abandoned unpaid online-gateway checkouts while preserving COD and paid/processed orders.
        $query->where(function ($q) {
            $q->whereRaw("LOWER(COALESCE(payment_method, '')) IN ('cod', 'cash_on_delivery', 'cash')")
                ->orWhereRaw("LOWER(COALESCE(payment_status, '')) IN ('paid', 'processing', 'refunded', 'partially_refunded')")
                ->orWhere(function ($txQuery) {
                    $txQuery->whereNotNull('transaction_id')
                        ->where('transaction_id', '!=', '');
                })
                ->orWhereRaw("LOWER(COALESCE(status, '')) IN ('processing', 'shipped', 'delivered', 'completed')");
        });

        $orders = $query
            ->with(['items.product.images', 'items.product.category.parent.parent.parent', 'items.variant'])
            ->latest()
            ->get();

        return response()->json(['status' => 'success', 'data' => $orders]);
    }

    private function guestOrderSummary($order): array
    {
        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'delivery_status' => $order->delivery_status,
            'fulfillment_status' => $order->fulfillment_status,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'subtotal' => (float) $order->subtotal,
            'discount' => (float) $order->discount,
            'tax' => (float) $order->tax,
            'shipping_cost' => (float) $order->shipping_cost,
            'total' => (float) $order->total,
            'shipping_method' => $order->shipping_method,
            'shipping_city' => $order->shipping_city,
            'shipping_state' => $order->shipping_state,
            'shipping_country' => $order->shipping_country,
            'courier_name' => $order->courier_name,
            'tracking_number' => $order->tracking_number,
            'tracking_url' => $order->tracking_url,
            'shipped_at' => $order->shipped_at,
            'created_at' => $order->created_at,
            'items' => $order->items,
            'status_histories' => $order->statusHistories,
        ];
    }

    public function show(Request $request, $id)
    {
        $cleanId = ltrim(trim((string) $id), '#');
        if ($cleanId === '') {
            return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
        }

        $user = auth('api')->user() ?? Auth::user();
        $relations = ['items.product.images', 'items.product.category.parent.parent.parent', 'items.variant', 'shippingAddress', 'statusHistories'];

        // 1. Running number: only the signed-in owner. Guests need the long order number.
        if (ctype_digit($cleanId)) {
            $order = Order::with($relations)->where('id', (int) $cleanId)->first();
            if (!$order) return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
            if ($user && (int) $order->user_id === (int) $user->id) {
                return response()->json(['status' => 'success', 'data' => $order]);
            }
            return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
        }

        // 2. Lookup by order_number or gateway transaction/session IDs:
        // Require either ownership by the authenticated user OR the order number with its email.
        $lowerId = strtolower($cleanId);
        $order = Order::with($relations)->where(function ($q) use ($cleanId, $lowerId) {
            $q->whereRaw('LOWER(order_number) = ?', [$lowerId])
              ->orWhere('transaction_id', $cleanId)
              ->orWhere('payment_details->zsi_pay_session_id', $cleanId)
              ->orWhere('payment_details->zsi_pay_provider_tx_id', $cleanId);
        })->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
        }

        // The header keeps the address out of server logs; the query is for older clients.
        $providedEmail = $request->header('X-Order-Email') ?: $request->query('email', '');
        $providedEmail = is_string($providedEmail) ? strtolower(trim($providedEmail)) : '';
        $orderEmail = strtolower(trim((string) ($order->shipping_email ?? '')));
        $userEmail = ($user && (!method_exists($user, 'hasVerifiedEmail') || $user->hasVerifiedEmail()))
            ? strtolower(trim((string) ($user->email ?? '')))
            : '';

        $isOwner = $user && (
            ((int) $order->user_id === (int) $user->id) ||
            ($userEmail !== '' && $orderEmail !== '' && $userEmail === $orderEmail)
        );
        $emailMatches = strtolower((string) $order->order_number) === $lowerId && $providedEmail !== '' && $orderEmail !== '' && hash_equals($orderEmail, $providedEmail);

        if (!$isOwner && !$emailMatches) {
            return response()->json([
                'status' => 'error',
                'message' => $user ? 'Order not found' : 'Unauthorized. Please provide the order email to track this order.',
            ], $user ? 404 : 401);
        }

        if (!$isOwner) {
            return response()->json(['status' => 'success', 'data' => $this->guestOrderSummary($order)]);
        }

        return response()->json(['status' => 'success', 'data' => $order]);
    }

    public function placeOrder(Request $request)
    {
        $user = auth('api')->user() ?? Auth::user();

        // M5: normalize before validation so 'COD' / ' cod ' cannot bypass checks.
        if ($request->has('payment_method')) {
            $request->merge(['payment_method' => strtolower(trim((string) $request->payment_method))]);
        }

        // Space-only নাম/address যেন পাশ না হয় — আগে trim, তারপর validate।
        if (is_array($request->address_data)) {
            $request->merge([
                'address_data' => collect($request->address_data)
                    ->map(fn ($v) => is_string($v) ? trim($v) : $v)
                    ->all(),
            ]);
        }

        // The order has one street field: the apartment number goes behind the street.
        $line2 = $request->input('address_data.addressLine2');
        if (is_string($line2) && is_string($request->input('address_data.addressLine1'))) {
            $request->validate(['address_data.addressLine2' => 'nullable|string|max:255']);
            $request->merge(['address_data' => array_merge($request->address_data, [
                'addressLine1' => \App\Support\StreetAddress::join($request->input('address_data.addressLine1'), $line2),
            ])]);
        }

        $request->validate([
            'items' => 'required|array|max:100',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            'shipping_address_id' => 'nullable|exists:addresses,id',
            'address_data' => 'nullable|array',
            'address_data.fullName' => 'required_without:shipping_address_id|required_with:address_data|string|max:120',
            'address_data.phone' => 'required_without:shipping_address_id|required_with:address_data|string|max:32',
            'address_data.country' => 'required_without:shipping_address_id|required_with:address_data|string|max:80',
            'address_data.addressLine1' => 'required_without:shipping_address_id|required_with:address_data|string|max:255',
            'address_data.addressLine2' => 'nullable|string|max:255',
            'address_data.city' => 'required_without:shipping_address_id|required_with:address_data|string|max:120',
            'address_data.state' => 'required_without:shipping_address_id|required_with:address_data|string|max:120',
            'address_data.postalCode' => 'required_without:shipping_address_id|required_with:address_data|string|max:20',
            'address_data.email' => 'nullable|email|max:255',
            'payment_method' => ['required', 'string', \Illuminate\Validation\Rule::in([
                'cod', 'cash_on_delivery', 'cash',
                'card', 'stripe_checkout', 'zsi_pay',
                'bkash', 'sslcommerz', 'paypal', 'googlepay',
                'google_pay', 'apple_pay', 'link', 'us_bank_account', 'amazon_pay',
            ])],
            'subtotal' => 'nullable|numeric',
            'original_subtotal' => 'nullable|numeric',
            'discount' => 'nullable|numeric',
            'coupon_code' => 'nullable|string',
            'coupon_type' => 'nullable|string',
            'coupon_value' => 'nullable|numeric',
            'total' => 'nullable|numeric',
            'expected_total' => 'nullable|numeric|min:0',
            'tax' => 'nullable|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'shipping_cost' => 'nullable|numeric|min:0',
            'shipping_method' => ['nullable', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'transaction_id' => 'nullable|string',
            'payment_status' => 'nullable|string|in:pending,processing,paid',
            'payment_gateway' => ['nullable', 'string', \Illuminate\Validation\Rule::in(['stripe', 'zsi_pay', 'zsipay'])],
            'payment_method_name' => 'nullable|string|max:150',
            'customer_timezone' => 'nullable|string|max:100',
            'idempotency_key' => 'nullable|string|min:16|max:128',
        ]);

        // M6: guests have no saved addresses; a bare shipping_address_id
        // must never produce an address-less order.
        if (!$user && empty($request->address_data)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Please provide your shipping address.',
            ], 422);
        }
        if (!$user
            && trim((string) ($request->input('address_data.email') ?? $request->input('email') ?? '')) === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Please provide an email address for order tracking.',
            ], 422);
        }

        // Reject disabled payment methods (e.g. COD when cod_enabled is off)
        $requestedMethod = strtolower(trim((string) $request->payment_method));

        // M4: idempotency — same key + same payload returns the first order.
        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
        if ($idempotencyKey !== '' && !preg_match('/^[A-Za-z0-9\-_]{16,128}$/', $idempotencyKey)) {
            return response()->json(['status' => 'error', 'message' => 'Invalid Idempotency-Key.'], 422);
        }
        $idempotencyHash = null;
        if ($idempotencyKey !== '') {
            $hashItems = collect($request->items)->map(fn ($i) => [
                'product_id' => (int) ($i['product_id'] ?? 0),
                'variant_id' => isset($i['variant_id']) ? (int) $i['variant_id'] : null,
                'quantity' => (int) ($i['quantity'] ?? 0),
            ])->sortBy(fn ($i) => $i['product_id'] . ':' . ($i['variant_id'] ?? 0))->values()->all();
            $addr = is_array($request->address_data) ? $request->address_data : [];
            $idempotencyHash = hash('sha256', json_encode([
                'items' => $hashItems,
                'payment_method' => $requestedMethod,
                'shipping_method' => strtolower(trim((string) ($request->shipping_method ?? ''))),
                'shipping_address_id' => $request->shipping_address_id ? (int) $request->shipping_address_id : null,
                'address' => [
                    'fullName' => trim((string) ($addr['fullName'] ?? '')),
                    'phone' => trim((string) ($addr['phone'] ?? '')),
                    'country' => trim((string) ($addr['country'] ?? '')),
                    'addressLine1' => trim((string) ($addr['addressLine1'] ?? '')),
                    'city' => trim((string) ($addr['city'] ?? '')),
                    'state' => trim((string) ($addr['state'] ?? '')),
                    'postalCode' => trim((string) ($addr['postalCode'] ?? '')),
                ],
                'coupon_code' => \App\Models\Coupon\Coupon::normalizeCode($request->coupon_code ?? ''),
                'email' => strtolower(trim((string) ($request->input('address_data.email') ?? $request->input('email') ?? ($user->email ?? '')))),
            ]));

            $existingOrder = Order::where('idempotency_key', $idempotencyKey)->first();
            if ($existingOrder) {
                $sameOwner = (!$existingOrder->user_id && !$user)
                    || ($existingOrder->user_id && $user && (int) $existingOrder->user_id === (int) $user->id);
                if (!$sameOwner || !hash_equals((string) $existingOrder->idempotency_payload_hash, $idempotencyHash)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Your order details have changed since the last try. Please reload the page and place the order again.',
                    ], 409);
                }
                return response()->json([
                    'status' => 'success',
                    'message' => 'Order placed successfully',
                    'order_id' => $existingOrder->id,
                    'order_number' => $existingOrder->order_number,
                    'total' => (float) $existingOrder->total,
                    'payment_fee' => (float) $existingOrder->payment_fee,
                    'payment_status' => $existingOrder->payment_status,
                    'idempotent_replay' => true,
                    'is_closed' => \App\Services\OrderPaymentClaim::isClosed($existingOrder),
                ]);
            }
        }
        if (in_array($requestedMethod, ['cod', 'cash_on_delivery', 'cash'], true)) {
            $codSetting = \App\Models\SiteSetting::where('group', 'payments')
                ->where('key', 'cod_enabled')
                ->value('value');
            $codEnabled = $codSetting !== null
                ? filter_var($codSetting, FILTER_VALIDATE_BOOLEAN)
                : false;
            if (!$codEnabled) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cash on delivery is not available.',
                ], 422);
            }
        }

        // A Stripe payment is always made for an order that exists already, so no
        // Stripe payment can belong to a new order. It is confirmed through
        // confirm-payment or the webhook; a number sent here is never saved.
        $sentTransactionId = trim((string) $request->input('transaction_id', ''));
        if ($sentTransactionId !== ''
            && ($request->input('payment_gateway') === 'stripe' || preg_match('/^(pi|cs|ch|py)_/', $sentTransactionId))) {
            return response()->json([
                'status' => 'error',
                'message' => 'This payment belongs to another order. Please place the order first and then pay for it.',
            ], 422);
        }

        // Just-in-Time (JIT) Supplier Sync on Checkout BEFORE opening DB transaction / taking order
        // (Amazon, CJ Dropshipping, AliExpress: only calls API if sync is stale; prevents overselling)
        $itemProductIds = collect($request->items)->pluck('product_id')->filter()->unique()->values()->toArray();
        if (!empty($itemProductIds)) {
            // Hidden products are left out here and refused below, without naming them.
            $dropshipItems = Product::whereIn('id', $itemProductIds)
                ->where('status', 'published')
                ->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('is_amazon_product', true)->whereNotNull('amazon_asin');
                    })->orWhere(function ($sub) {
                        $sub->where('is_cj_product', true)->whereNotNull('cj_product_id');
                    })->orWhere(function ($sub) {
                        $sub->where('is_aliexpress_product', true)->whereNotNull('aliexpress_product_id');
                    })->orWhere(function ($sub) {
                        $sub->where('is_walmart_product', true)->whereNotNull('walmart_item_id');
                    })->orWhere(function ($sub) {
                        $sub->where('is_alibaba_product', true)->whereNotNull('alibaba_product_id');
                    });
                })
                ->get();

            if ($dropshipItems->isNotEmpty()) {
                $syncService = app(\App\Services\InventorySyncService::class);
                $itemsByProduct = collect($request->items)->groupBy('product_id');

                foreach ($dropshipItems as $dropshipProd) {
                    try {
                        $jitRes = $syncService->jitSyncProduct($dropshipProd->id, 'checkout');
                        $reason = (string) ($jitRes['reason'] ?? '');
                        $syncDisabled = str_contains($reason, 'disabled');
                        // Fail closed: only a fresh/synced verification (or a
                        // deliberately disabled sync / non-dropship product)
                        // may proceed. 'sync_in_progress' proves nothing
                        // about current supplier stock (S4).
                        $attemptedFailed = empty($jitRes['synced']) && empty($jitRes['fresh']) && !$syncDisabled
                            && $reason !== 'not_dropship_product';
                        if ($attemptedFailed) {
                            return response()->json([
                                'status' => 'error',
                                'message' => "Sorry, we could not verify supplier availability for '{$dropshipProd->name}' right now. Please try again in a few minutes.",
                            ], 422);
                        }
                        if (!empty($jitRes['synced']) || !empty($jitRes['fresh'])) {
                            $dropshipProd->refresh();
                            if ((int) $dropshipProd->stock_quantity <= 0 && !$dropshipProd->continue_selling) {
                                return response()->json([
                                    'status' => 'error',
                                    'message' => "Sorry, '{$dropshipProd->name}' is currently out of stock.",
                                ], 422);
                            }

                            if (!$dropshipProd->continue_selling) {
                                foreach ($itemsByProduct->get($dropshipProd->id, []) as $reqItem) {
                                    $vId = $reqItem['variant_id'] ?? null;
                                    if ($vId) {
                                        $v = \App\Models\ProductVariant::find($vId);
                                        if ($v && (int) $v->available_quantity <= 0) {
                                            return response()->json([
                                                'status' => 'error',
                                                'message' => "Sorry, selected variant of '{$dropshipProd->name}' is currently out of stock.",
                                            ], 422);
                                        }
                                    }
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning("Supplier JIT sync on checkout failed for #{$dropshipProd->id}: " . $e->getMessage());
                        return response()->json([
                            'status' => 'error',
                            'message' => "Sorry, we could not verify supplier availability for '{$dropshipProd->name}' right now. Please try again in a few minutes.",
                        ], 422);
                    }
                }
            }
        }

        try {
            $order = DB::transaction(function () use ($request, $user, $requestedMethod, $idempotencyKey, $idempotencyHash) {
                $address = null;
                $shippingFirstName = '';
                $shippingLastName = '';
                $shippingEmail = '';
                $shippingPhone = '';
                $shippingCountry = '';
                $shippingStreetAddress = '';
                $shippingCity = '';
                $shippingState = '';
                $shippingZipCode = '';

                if ($request->shipping_address_id && $user) {
                    $address = $user->addresses()->findOrFail($request->shipping_address_id);
                    $shippingFirstName = $address->first_name;
                    $shippingLastName = $address->last_name;
                    $shippingEmail = $address->email;
                    $shippingPhone = $address->phone;
                    $shippingCountry = $address->country;
                    $shippingStreetAddress = $address->street_address;
                    $shippingCity = $address->city;
                    $shippingState = $address->state;
                    $shippingZipCode = $address->zip_code ?? $address->postal_code;
                } else if ($request->address_data) {
                    $nameParts = explode(' ', $request->address_data['fullName'] ?? '', 2);
                    $shippingFirstName = $nameParts[0] ?? '';
                    $shippingLastName = $nameParts[1] ?? '';
                    $shippingEmail = $request->address_data['email'] ?? $request->email ?? ($user ? $user->email : '');
                    $shippingPhone = $request->address_data['phone'] ?? '';
                    $shippingCountry = $request->address_data['country'] ?? '';
                    $shippingStreetAddress = $request->address_data['addressLine1'] ?? '';
                    $shippingCity = $request->address_data['city'] ?? '';
                    $shippingState = $request->address_data['state'] ?? '';
                    $shippingZipCode = $request->address_data['postalCode'] ?? '';

                    if ($user) {
                        $address = $user->addresses()->create([
                            'first_name' => $shippingFirstName,
                            'last_name' => $shippingLastName,
                            'email' => $shippingEmail ?: $user->email,
                            'phone' => $shippingPhone,
                            'country' => $shippingCountry,
                            'street_address' => $shippingStreetAddress,
                            'city' => $shippingCity,
                            'state' => $shippingState,
                            'zip_code' => $shippingZipCode,
                            'type' => 'shipping',
                            'is_default' => $request->address_data['isDefault'] ?? false,
                        ]);
                    }
                }

                // H1: lock product/variant rows (sorted ids = no deadlock) and
                // aggregate duplicate lines before any stock check.
                $requestedProductIds = collect($request->items)->pluck('product_id')->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
                $requestedVariantIds = collect($request->items)->pluck('variant_id')->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
                $lockedProducts = Product::whereIn('id', $requestedProductIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $lockedVariants = $requestedVariantIds
                    ? ProductVariant::whereIn('id', $requestedVariantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                    : collect();

                $aggregateVariantQty = [];
                $aggregateProductQty = [];
                foreach ($request->items as $aggItem) {
                    $aggQty = (int) $aggItem['quantity'];
                    if (!empty($aggItem['variant_id'])) {
                        $vid = (int) $aggItem['variant_id'];
                        $aggregateVariantQty[$vid] = ($aggregateVariantQty[$vid] ?? 0) + $aggQty;
                    } else {
                        $pid = (int) $aggItem['product_id'];
                        $aggregateProductQty[$pid] = ($aggregateProductQty[$pid] ?? 0) + $aggQty;
                    }
                }

                // Resolve authoritative item prices & subtotal server-side first
                $resolvedItems = [];
                $serverOriginalSubtotal = 0.0;
                $serverSubtotal = 0.0;

                foreach ($request->items as $item) {
                    $product = $lockedProducts->get((int) $item['product_id']);
                    if (!$product) {
                        throw new \Illuminate\Database\Eloquent\ModelNotFoundException('Product not found.');
                    }
                    if ($product->status !== 'published') {
                        throw new \DomainException('An item in your cart is not available for purchase. Please remove it and try again.');
                    }
                    $quantity = (int) $item['quantity'];

                    $variant = null;
                    if (isset($item['variant_id']) && $item['variant_id']) {
                        // Variant must belong to this product; never trust a bare variant_id (price comes from the variant).
                        $variant = $lockedVariants->get((int) $item['variant_id']);
                        if (!$variant || (int) $variant->product_id !== (int) $product->id) {
                            throw new \DomainException('Selected variant is not available for this product.');
                        }
                        // H1: aggregate quantity across duplicate lines, not per line.
                        if (!$product->continue_selling && $variant->available_quantity < ($aggregateVariantQty[(int) $variant->id] ?? $quantity)) {
                            throw new \DomainException("Product variant '{$variant->combination_label}' is out of stock or does not have enough quantity.");
                        }
                    } elseif (!$product->continue_selling && $product->stock_quantity < ($aggregateProductQty[(int) $product->id] ?? $quantity)) {
                        throw new \DomainException("Product '{$product->name}' is out of stock or does not have enough quantity.");
                    }

                    if ($variant) {
                        if ((float) ($variant->discount_price ?? 0) > 0) {
                            $unitPrice = (float) $variant->discount_price;
                            $unitOrig = (float) (($variant->price ?? 0) > 0 ? $variant->price : $unitPrice);
                        } elseif ((float) ($variant->price ?? 0) > 0) {
                            $unitPrice = (float) $variant->price;
                            $unitOrig = $unitPrice;
                        } else {
                            throw new \DomainException("Product variant '{$variant->combination_label}' is currently unavailable for purchase.");
                        }
                    } elseif ((float) ($product->sale_price ?? 0) > 0) {
                        $unitPrice = (float) $product->sale_price;
                        $unitOrig = (float) ($product->price > 0 ? $product->price : $unitPrice);
                    } else {
                        $unitPrice = (float) $product->price;
                        $unitOrig = (float) (($product->original_price ?? 0) > $unitPrice ? $product->original_price : $unitPrice);
                    }

                    if ($unitPrice <= 0) {
                        throw new \DomainException("Product '{$product->name}' is currently unavailable for purchase.");
                    }

                    $serverSubtotal += ($unitPrice * $quantity);
                    $serverOriginalSubtotal += ($unitOrig * $quantity);

                    $resolvedItems[] = [
                        'product' => $product,
                        'variant' => $variant,
                        'variant_id' => $variant?->id,
                        'quantity' => $quantity,
                        'price' => $unitPrice,
                        'raw' => $item,
                    ];
                }

                $serverSubtotal = round($serverSubtotal, 2);
                $serverOriginalSubtotal = round($serverOriginalSubtotal, 2);

                if (!is_finite($serverSubtotal) || $serverSubtotal > (float) config('cart.max_total', 100000000)) {
                    throw new \DomainException('Order total exceeds the maximum allowed amount.');
                }

                // Re-validate coupon server-side & compute authoritative discount
                $serverDiscount = 0.0;
                $couponRecord = null;
                $couponCode = \App\Models\Coupon\Coupon::normalizeCode($request->coupon_code ?? '');
                if ($couponCode !== '') {
                    $couponRecord = \App\Models\Coupon\Coupon::whereRaw('UPPER(TRIM(code)) = ?', [$couponCode])->lockForUpdate()->first();
                    if (!$couponRecord || !$couponRecord->isValid()) {
                        throw new \DomainException('Coupon is invalid or expired.');
                    }
                    if ($couponRecord->hasUsageLimit()) {
                        throw new \DomainException('Coupon usage limit has been reached.');
                    }
                    if ($couponRecord->per_user_limit) {
                        if (!$user) {
                            throw new \DomainException('Please sign in to use this coupon.');
                        }
                        if ($couponRecord->hasPerUserLimitReached((int) $user->id)) {
                            throw new \DomainException('You have already used this coupon the maximum number of times.');
                        }
                    }
                    if ($couponRecord->min_amount && $serverSubtotal < (float) $couponRecord->min_amount) {
                        throw new \DomainException("Minimum order amount of {$couponRecord->min_amount} is required for this coupon.");
                    }

                    // Enforce user-restricted coupon associations (A3)
                    $userAssociations = $couponRecord->associations()->where('item_type', 'user')->get();
                    if ($userAssociations->isNotEmpty()) {
                        if (!$user) {
                            throw new \DomainException('Please sign in to use this coupon.');
                        }
                        if (!$userAssociations->contains('item_id', $user->id)) {
                            throw new \DomainException('This coupon is not valid for your account.');
                        }
                    }

                    // Enforce product-restricted coupon associations (A3).
                    // H2: discount base is the ELIGIBLE items' subtotal only,
                    // never the whole cart subtotal.
                    $productAssociations = $couponRecord->associations()->where('item_type', 'product')->get();
                    $eligibleSubtotal = $serverSubtotal;
                    if ($productAssociations->isNotEmpty()) {
                        $eligibleProductIds = $productAssociations->pluck('item_id')->map(fn ($v) => (int) $v)->all();
                        $eligibleSubtotal = 0.0;
                        foreach ($resolvedItems as $resolved) {
                            if (in_array((int) $resolved['product']->id, $eligibleProductIds, true)) {
                                $eligibleSubtotal += $resolved['price'] * $resolved['quantity'];
                            }
                        }
                        $eligibleSubtotal = round($eligibleSubtotal, 2);
                        if ($eligibleSubtotal <= 0) {
                            throw new \DomainException('This coupon cannot be applied to the items in your order.');
                        }
                    }

                    $serverDiscount = round((float) $couponRecord->getDiscountAmount($eligibleSubtotal), 2);
                    $serverDiscount = min($serverDiscount, $eligibleSubtotal);
                }

                // Compute authoritative shipping cost server-side from shipping_methods (A2)
                $shippingCost = 0.0;
                $shippingMethodName = null;
                $requestedShippingMethod = trim((string) ($request->shipping_method ?? ''));
                if ($requestedShippingMethod !== '') {
                    $shippingMethodRecord = \App\Models\ShippingMethod::where('is_active', true)
                        ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($requestedShippingMethod)])
                        ->first();
                    if (!$shippingMethodRecord) {
                        throw new \DomainException('Selected shipping method is not available.');
                    }
                    $shippingCost = max(0.0, round((float) $shippingMethodRecord->cost, 2));
                    $shippingMethodName = $shippingMethodRecord->name;
                } else {
                    $defaultShippingMethod = \App\Models\ShippingMethod::where('is_active', true)
                        ->orderBy('cost')
                        ->first();
                    if ($defaultShippingMethod) {
                        // cost 0 method থাকলে সেটাই free shipping (DB থেকে manage)
                        $shippingCost = max(0.0, round((float) $defaultShippingMethod->cost, 2));
                        $shippingMethodName = $defaultShippingMethod->name;
                    } else {
                        throw new \DomainException('No shipping method is available for your address. Please contact support.');
                    }
                }

                $taxableBase = max(0.0, round($serverSubtotal - $serverDiscount, 2));
                $taxAmount = 0.0;
                $taxRate = 0.0;
                $taxDetails = null;

                // Compute authoritative tax server-side via StripeService (with local taxes table fallback) (A2)
                if ($taxableBase > 0) {
                    $taxAddress = [
                        'country' => $address ? $address->country : $shippingCountry,
                        'state' => $address ? $address->state : $shippingState,
                        'city' => $address ? $address->city : $shippingCity,
                        'postalCode' => $address ? ($address->zip_code ?? $address->postal_code) : $shippingZipCode,
                        'addressLine1' => $address ? $address->street_address : $shippingStreetAddress,
                    ];

                    $taxLineItems = [];
                    $discountFactor = $serverSubtotal > 0 ? ($taxableBase / $serverSubtotal) : 1.0;
                    foreach ($resolvedItems as $resolved) {
                        $taxLineItems[] = [
                            'product_id' => $resolved['product']->id,
                            'variant_id' => $resolved['variant_id'],
                            'name' => $resolved['product']->name,
                            'price' => round($resolved['price'] * $discountFactor, 4),
                            'quantity' => $resolved['quantity'],
                        ];
                    }

                    try {
                        $taxResult = app(\App\Services\Gateways\StripeService::class)
                            ->calculateTax($taxAddress, $taxableBase, $taxLineItems);
                        if (!empty($taxResult['success'])) {
                            $taxAmount = max(0.0, round((float) ($taxResult['tax_amount'] ?? 0), 2));
                            $taxRate = max(0.0, (float) ($taxResult['tax_rate'] ?? 0));
                            $taxDetails = \App\Services\OrderTaxService::details($taxResult, $taxLineItems);
                        }
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Server-side tax calculation failed during placeOrder: ' . $e->getMessage());
                        $countryToMatch = $taxAddress['country'] ?? '';
                        $stateToMatch = $taxAddress['state'] ?? '';
                        if ($countryToMatch && $stateToMatch) {
                            $taxRecord = DB::table('taxes')
                                ->whereRaw('LOWER(TRIM(country)) = ?', [strtolower(trim($countryToMatch))])
                                ->whereRaw('LOWER(TRIM(state)) = ?', [strtolower(trim($stateToMatch))])
                                ->first();
                            if ($taxRecord) {
                                $taxRate = max(0.0, (float) $taxRecord->tax_rate);
                                $taxAmount = round(($taxableBase * $taxRate) / 100, 2);
                            }
                        }
                    }
                }

                // The Cash on Delivery fee from the payment settings.
                $paymentFee = in_array($requestedMethod, ['cod', 'cash_on_delivery', 'cash'], true)
                    ? max(0.0, round((float) \App\Models\SiteSetting::where('group', 'payments')->where('key', 'cod_extra_fee')->value('value'), 2))
                    : 0.0;

                $serverTotal = max(0.0, round($taxableBase + $shippingCost + $taxAmount + $paymentFee, 2));

                $expectedTotal = $request->input('expected_total');
                if ($expectedTotal !== null && abs(round((float) $expectedTotal * 100) - round($serverTotal * 100)) > 1) {
                    throw new \App\Exceptions\OrderTotalChangedException($serverTotal);
                }

                $paymentGateway = $request->input('payment_gateway') ?: (in_array($request->payment_method, ['card', 'stripe_checkout', 'google_pay', 'apple_pay', 'link', 'us_bank_account', 'amazon_pay'], true) ? 'stripe' : null);

                // A new order is always unpaid; only a verified payment changes that.
                $paymentStatus = 'pending';

                // M7: never attach a guest order to an account by email match.
                // The verified owner can still see it after login via the
                // email scope in index()/show(); ownership is not transferred.
                $orderUserId = $user ? $user->id : null;

                $customerTimezone = $request->input('customer_timezone');
                $paymentDetails = null;
                if (is_string($customerTimezone) && $customerTimezone !== '' && in_array($customerTimezone, \DateTimeZone::listIdentifiers(), true)) {
                    $paymentDetails = ['customer_timezone' => $customerTimezone];
                }

                // H1/H4: stock is deducted now only for COD orders;
                // gateway orders deduct when the payment is confirmed.
                $shouldDeductStock = in_array($requestedMethod, ['cod', 'cash_on_delivery', 'cash'], true);

                $order = Order::create([
                    'order_number' => 'ORD-' . strtoupper(Str::random(10)),
                    'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                    'idempotency_payload_hash' => $idempotencyHash,
                    'user_id' => $orderUserId,
                    'original_subtotal' => $serverOriginalSubtotal,
                    'subtotal' => $serverSubtotal,
                    'discount' => $serverDiscount,
                    'coupon_code' => $couponRecord ? $couponRecord->code : null,
                    'coupon_type' => $couponRecord ? $couponRecord->type : null,
                    'coupon_value' => $couponRecord ? $couponRecord->value : null,
                    'tax' => $taxAmount,
                    'tax_rate' => $taxRate,
                    'tax_details' => $taxDetails,
                    'shipping_cost' => $shippingCost,
                    'payment_fee' => $paymentFee,
                    'total' => $serverTotal,
                    'status' => 'pending',
                    'payment_method' => $request->payment_method,
                    'payment_method_name' => $request->input('payment_method_name'),
                    'payment_gateway' => $paymentGateway,
                    'payment_status' => $paymentStatus,
                    'stock_deducted' => $shouldDeductStock,
                    'payment_details' => $paymentDetails,
                    'shipping_method' => $shippingMethodName,
                    'shipping_address_id' => $address ? $address->id : null,
                    
                    // Address snapshot
                    'shipping_first_name' => $shippingFirstName,
                    'shipping_last_name' => $shippingLastName,
                    'shipping_email' => $shippingEmail,
                    'shipping_phone' => $shippingPhone,
                    'shipping_country' => $shippingCountry,
                    'shipping_street_address' => $shippingStreetAddress,
                    'shipping_city' => $shippingCity,
                    'shipping_state' => $shippingState,
                    'shipping_zip_code' => $shippingZipCode,
                ]);

                if ($couponRecord) {
                    \App\Models\Coupon\CouponUsage::create([
                        'coupon_id' => $couponRecord->id,
                        'user_id' => $orderUserId,
                        'order_id' => $order->id,
                        'used_at' => now(),
                    ]);
                }

                // H1: conditional atomic decrement of the aggregated quantity.
                // Row locks above serialize concurrent checkouts on MySQL;
                // the WHERE stock>=qty guard makes oversell impossible even
                // if a lock is ever bypassed. 0 affected rows = rollback.
                if ($shouldDeductStock) {
                    foreach ($aggregateVariantQty as $variantId => $aggQty) {
                        $variantModel = $lockedVariants->get((int) $variantId);
                        $ownerProduct = $variantModel ? $lockedProducts->get((int) $variantModel->product_id) : null;
                        if ($ownerProduct && $ownerProduct->continue_selling) {
                            ProductVariant::whereKey($variantId)->decrement('available_quantity', $aggQty);
                        } else {
                            $updated = ProductVariant::whereKey($variantId)
                                ->where('available_quantity', '>=', $aggQty)
                                ->decrement('available_quantity', $aggQty);
                            if (!$updated) {
                                throw new \DomainException('One or more items just went out of stock. Please review your cart.');
                            }
                        }
                    }
                    if ($aggregateVariantQty) {
                        Product::refreshStockTotals($lockedVariants->pluck('product_id'));
                    }
                    foreach ($aggregateProductQty as $productId => $aggQty) {
                        $productModel = $lockedProducts->get((int) $productId);
                        if ($productModel && $productModel->continue_selling) {
                            Product::whereKey($productId)->decrement('stock_quantity', $aggQty);
                        } else {
                            $updated = Product::whereKey($productId)
                                ->where('stock_quantity', '>=', $aggQty)
                                ->decrement('stock_quantity', $aggQty);
                            if (!$updated) {
                                throw new \DomainException('One or more items just went out of stock. Please review your cart.');
                            }
                        }
                    }
                }

                foreach ($resolvedItems as $resolved) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $resolved['product']->id,
                        'variant_id' => $resolved['variant_id'],
                        'quantity' => $resolved['quantity'],
                        'price' => $resolved['price'],
                    ]);
                }

                // Gateway orders leave the cart alone until they are paid (#13).
                if ($shouldDeductStock) {
                    \App\Services\OrderCartService::removeOrderedItems($order);
                }

                return $order;
            });

            if (in_array($requestedMethod, ['cod', 'cash_on_delivery', 'cash'], true)) {
                app(\App\Services\OrderEmailService::class)->sendOrderConfirmation($order);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Order placed successfully',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'total' => (float) $order->total,
                'payment_fee' => (float) $order->payment_fee,
                'payment_status' => $order->payment_status,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // M4: concurrent double-submit lost the unique-index race;
            // return the winner's order instead of a 500.
            if ($idempotencyKey !== '') {
                $winner = Order::where('idempotency_key', $idempotencyKey)->first();
                if ($winner && hash_equals((string) $winner->idempotency_payload_hash, (string) $idempotencyHash)) {
                    return response()->json([
                        'status' => 'success',
                        'message' => 'Order placed successfully',
                        'order_id' => $winner->id,
                        'order_number' => $winner->order_number,
                        'total' => (float) $winner->total,
                        'payment_fee' => (float) $winner->payment_fee,
                        'payment_status' => $winner->payment_status,
                        'idempotent_replay' => true,
                        'is_closed' => \App\Services\OrderPaymentClaim::isClosed($winner),
                    ]);
                }
            }
            \Illuminate\Support\Facades\Log::error('Order placement failed: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'status' => 'error',
                'message' => 'Unable to place order. Please try again.'
            ], 500);
        } catch (\App\Exceptions\OrderTotalChangedException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'data' => ['code' => 'total_changed', 'total' => $e->total],
            ], 409);
        } catch (\DomainException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'One or more items in your order could not be found.'
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Order placement failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Unable to place order. Please try again.'
            ], 500);
        }
    }

    /**
     * Confirm a pending Stripe order after PaymentIntent succeeds (#13).
     * Idempotent — webhook may already have marked the order paid.
     */
    public function confirmPayment(Request $request, $id)
    {
        $request->validate([
            'transaction_id' => 'required|string|max:255',
            'order_number' => 'nullable|string|max:100',
            'payment_method' => 'nullable|string|max:100',
            'payment_method_name' => 'nullable|string|max:150',
        ]);

        // The order number is the proof for everybody except the signed-in owner,
        // and the answer is the same for a wrong number and an unknown order.
        $order = Order::find($id);
        $user = auth('api')->user() ?? Auth::user();
        $isOwner = $order && $user && $order->user_id && (int) $order->user_id === (int) $user->id;
        $belongsToOther = $order && $user && $order->user_id && !$isOwner;
        $knowsNumber = $order && hash_equals((string) $order->order_number, trim((string) $request->input('order_number', '')));
        if (!$order || $belongsToOther || (!$isOwner && !$knowsNumber)) {
            return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
        }
        if ($order->payment_status === 'paid') {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'order_id' => $order->id,
                    'payment_status' => 'paid',
                ],
            ]);
        }

        $confirmState = strtolower((string) ($order->delivery_status ?: $order->status));
        if (in_array($confirmState, ['cancelled', 'refunded'], true)
            || in_array(strtolower((string) $order->payment_status), ['refunded', 'partially_refunded'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'This order was cancelled. Any payment taken will be refunded.',
            ], 422);
        }

        $txId = (string) $request->transaction_id;
        if (!str_starts_with($txId, 'pi_')) {
            return response()->json(['status' => 'error', 'message' => 'Invalid transaction'], 422);
        }
        $stripeSecret = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret')
            ?: config('services.stripe.env_secret');
        if (!$stripeSecret) {
            return response()->json(['status' => 'error', 'message' => 'Payment gateway not configured'], 422);
        }

        \Stripe\Stripe::setApiKey($stripeSecret);
        try {
            $payments = app(\App\Services\Gateways\StripeOrderPayment::class);
            $problem = $payments->settle($order, $payments->retrieve($txId), 'confirm-payment endpoint');
        } catch (\Stripe\Exception\ApiErrorException $e) {
            \Illuminate\Support\Facades\Log::warning('confirm-payment: Stripe did not return the payment', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
            $problem = 'This payment could not be checked. Please try again in a moment.';
        }
        if ($problem !== null) {
            return response()->json(['status' => 'error', 'message' => $problem], 422);
        }

        // Only a verified payment may relabel the order's payment method;
        // guests must not tamper with it before verification.
        if ($request->filled('payment_method')
            && in_array(strtolower((string) $request->payment_method), ['card', 'stripe_checkout', 'google_pay', 'apple_pay', 'link', 'us_bank_account', 'amazon_pay'], true)) {
            $order->update([
                'payment_method' => strtolower((string) $request->payment_method),
                'payment_method_name' => $request->input('payment_method_name'),
            ]);
        }

        $order->refresh();
        return response()->json([
            'status' => 'success',
            'data' => [
                'order_id' => $order->id,
                'payment_status' => $order->payment_status,
            ],
        ]);
    }
}
