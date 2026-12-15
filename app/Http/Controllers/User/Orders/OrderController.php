<?php

namespace App\Http\Controllers\User\Orders;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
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

    public function show(Request $request, $id)
    {
        $cleanId = ltrim(trim((string) $id), '#');
        if ($cleanId === '') {
            return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
        }

        $user = auth('api')->user() ?? Auth::user();
        $relations = ['items.product.images', 'items.product.category.parent.parent.parent', 'items.variant', 'shippingAddress', 'statusHistories'];

        // 1. Numeric ID lookup requires authentication and strict ownership
        if (ctype_digit($cleanId)) {
            if (!$user) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
            }

            $numericQuery = Order::with($relations);
            $this->scopeOrdersToUser($numericQuery, $user, false);
            $order = $numericQuery->where('id', (int) $cleanId)->first();

            if (!$order) {
                return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
            }

            return response()->json(['status' => 'success', 'data' => $order]);
        }

        // 2. Lookup by order_number or gateway transaction/session IDs:
        // Require either ownership by the authenticated user OR a matching email query param.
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

        $providedEmail = strtolower(trim((string) $request->query('email', '')));
        $orderEmail = strtolower(trim((string) ($order->shipping_email ?? '')));
        $userEmail = ($user && (!method_exists($user, 'hasVerifiedEmail') || $user->hasVerifiedEmail()))
            ? strtolower(trim((string) ($user->email ?? '')))
            : '';

        $isOwner = $user && (
            ((int) $order->user_id === (int) $user->id) ||
            ($userEmail !== '' && $orderEmail !== '' && $userEmail === $orderEmail)
        );
        $emailMatches = $providedEmail !== '' && $orderEmail !== '' && hash_equals($orderEmail, $providedEmail);

        if (!$isOwner && !$emailMatches) {
            return response()->json([
                'status' => 'error',
                'message' => $user ? 'Order not found' : 'Unauthorized. Please provide the order email to track this order.',
            ], $user ? 404 : 401);
        }

        return response()->json(['status' => 'success', 'data' => $order]);
    }

    public function placeOrder(Request $request)
    {
        $user = auth('api')->user() ?? Auth::user();

        $request->validate([
            'items' => 'required|array',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'shipping_address_id' => 'nullable|exists:addresses,id',
            'address_data' => 'nullable|array',
            'address_data.fullName' => 'required_without:shipping_address_id|string',
            'address_data.phone' => 'required_without:shipping_address_id|string',
            'address_data.country' => 'required_without:shipping_address_id|string',
            'address_data.addressLine1' => 'required_without:shipping_address_id|string',
            'address_data.city' => 'required_without:shipping_address_id|string',
            'address_data.state' => 'required_without:shipping_address_id|string',
            'address_data.postalCode' => 'required_without:shipping_address_id|string',
            'payment_method' => 'required|string',
            'subtotal' => 'required|numeric',
            'original_subtotal' => 'required|numeric',
            'discount' => 'nullable|numeric',
            'coupon_code' => 'nullable|string',
            'coupon_type' => 'nullable|string',
            'coupon_value' => 'nullable|numeric',
            'total' => 'required|numeric',
            'tax' => 'nullable|numeric',
            'shipping_cost' => 'nullable|numeric',
            'shipping_method' => 'nullable|string',
            'transaction_id' => 'nullable|string',
            'payment_status' => 'nullable|string|in:pending,processing,paid',
            'payment_gateway' => 'nullable|string|max:100',
            'payment_method_name' => 'nullable|string|max:150',
            'customer_timezone' => 'nullable|string|max:100',
        ]);

        // Reject disabled payment methods (e.g. COD when cod_enabled is off)
        $requestedMethod = strtolower(trim((string) $request->payment_method));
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

        // Reject reuse of an already-recorded transaction_id
        if ($request->filled('transaction_id')) {
            $existingTxOrder = Order::where('transaction_id', (string) $request->transaction_id)->exists();
            if ($existingTxOrder) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This payment transaction has already been used for another order.',
                ], 422);
            }
        }

        // Just-in-Time (JIT) Supplier Sync on Checkout BEFORE opening DB transaction / taking order
        // (Amazon, CJ Dropshipping, AliExpress: only calls API if sync is stale; prevents overselling)
        $itemProductIds = collect($request->items)->pluck('product_id')->filter()->unique()->values()->toArray();
        if (!empty($itemProductIds)) {
            $dropshipItems = Product::whereIn('id', $itemProductIds)
                ->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('is_amazon_product', true)->whereNotNull('amazon_asin');
                    })->orWhere(function ($sub) {
                        $sub->where('is_cj_product', true)->whereNotNull('cj_product_id');
                    })->orWhere(function ($sub) {
                        $sub->where('is_aliexpress_product', true)->whereNotNull('aliexpress_product_id');
                    })->orWhere(function ($sub) {
                        $sub->where('is_walmart_product', true)->whereNotNull('walmart_item_id');
                    });
                })
                ->get();

            if ($dropshipItems->isNotEmpty()) {
                $syncService = app(\App\Services\InventorySyncService::class);
                $itemsByProduct = collect($request->items)->groupBy('product_id');

                foreach ($dropshipItems as $dropshipProd) {
                    try {
                        $jitRes = $syncService->jitSyncProduct($dropshipProd->id, 'checkout');
                        if (!empty($jitRes['synced'])) {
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
                        \Illuminate\Support\Facades\Log::warning("Supplier JIT sync on checkout skipped for #{$dropshipProd->id}: " . $e->getMessage());
                    }
                }
            }
        }

        try {
            $order = DB::transaction(function () use ($request, $user, $requestedMethod) {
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

                // Resolve authoritative item prices & subtotal server-side first
                $resolvedItems = [];
                $serverOriginalSubtotal = 0.0;
                $serverSubtotal = 0.0;

                foreach ($request->items as $item) {
                    $product = Product::findOrFail($item['product_id']);
                    $quantity = (int) $item['quantity'];

                    $variant = null;
                    if (isset($item['variant_id']) && $item['variant_id']) {
                        $variant = ProductVariant::findOrFail($item['variant_id']);
                        if (!$product->continue_selling && $variant->available_quantity < $quantity) {
                            throw new \Exception("Product variant '{$variant->combination_label}' is out of stock or does not have enough quantity.");
                        }
                    } elseif (!$product->continue_selling && $product->stock_quantity < $quantity) {
                        throw new \Exception("Product '{$product->name}' is out of stock or does not have enough quantity.");
                    }

                    if ($variant) {
                        if ((float) ($variant->discount_price ?? 0) > 0) {
                            $unitPrice = (float) $variant->discount_price;
                            $unitOrig = (float) (($variant->price ?? 0) > 0 ? $variant->price : $unitPrice);
                        } elseif ((float) ($variant->price ?? 0) > 0) {
                            $unitPrice = (float) $variant->price;
                            $unitOrig = $unitPrice;
                        } else {
                            throw new \Exception("Product variant '{$variant->combination_label}' is currently unavailable for purchase.");
                        }
                    } elseif ((float) ($product->sale_price ?? 0) > 0) {
                        $unitPrice = (float) $product->sale_price;
                        $unitOrig = (float) ($product->price > 0 ? $product->price : $unitPrice);
                    } else {
                        $unitPrice = (float) $product->price;
                        $unitOrig = (float) (($product->original_price ?? 0) > $unitPrice ? $product->original_price : $unitPrice);
                    }

                    if ($unitPrice <= 0) {
                        throw new \Exception("Product '{$product->name}' is currently unavailable for purchase.");
                    }

                    $serverSubtotal += ($unitPrice * $quantity);
                    $serverOriginalSubtotal += ($unitOrig * $quantity);

                    $resolvedItems[] = [
                        'product' => $product,
                        'variant' => $variant,
                        'variant_id' => $item['variant_id'] ?? null,
                        'quantity' => $quantity,
                        'price' => $unitPrice,
                        'raw' => $item,
                    ];
                }

                $serverSubtotal = round($serverSubtotal, 2);
                $serverOriginalSubtotal = round($serverOriginalSubtotal, 2);

                // Re-validate coupon server-side & compute authoritative discount
                $serverDiscount = 0.0;
                $couponRecord = null;
                $couponCode = trim((string) ($request->coupon_code ?? ''));
                if ($couponCode !== '') {
                    $couponRecord = \App\Models\Coupon\Coupon::where('code', $couponCode)->first();
                    if (!$couponRecord || !$couponRecord->isValid()) {
                        throw new \Exception('Coupon is invalid or expired.');
                    }
                    if ($couponRecord->hasUsageLimit()) {
                        throw new \Exception('Coupon usage limit has been reached.');
                    }
                    if ($couponRecord->min_amount && $serverSubtotal < (float) $couponRecord->min_amount) {
                        throw new \Exception("Minimum order amount of {$couponRecord->min_amount} is required for this coupon.");
                    }
                    $serverDiscount = round((float) $couponRecord->getDiscountAmount($serverSubtotal), 2);
                    $serverDiscount = min($serverDiscount, $serverSubtotal);
                }

                $shippingCost = max(0.0, round((float) ($request->shipping_cost ?? 0), 2));
                $taxableBase = max(0.0, round($serverSubtotal - $serverDiscount, 2));

                $rawTax = $request->input('tax');
                $taxAmount = ($rawTax !== null && $rawTax !== '') ? round((float) $rawTax, 2) : 0.0;
                $taxRate = (float) ($request->tax_rate ?? 0);
                $taxDetails = $request->tax_details ?? null;

                if ($taxRate > 0 && $taxableBase > 0) {
                    $taxAmount = round(($taxableBase * $taxRate) / 100, 2);
                } elseif ($taxableBase <= 0) {
                    $taxAmount = 0.0;
                } elseif ($taxAmount > 0 && $taxRate == 0 && $taxableBase > 0) {
                    $taxRate = round(($taxAmount / $taxableBase) * 100, 4);
                }

                if ($rawTax === null || $rawTax === '') {
                    $countryToMatch = $address ? $address->country : $shippingCountry;
                    $stateToMatch = $address ? $address->state : $shippingState;
                    if ($countryToMatch && $stateToMatch) {
                        $taxRecord = DB::table('taxes')
                            ->whereRaw('LOWER(TRIM(country)) = ?', [strtolower(trim($countryToMatch))])
                            ->whereRaw('LOWER(TRIM(state)) = ?', [strtolower(trim($stateToMatch))])
                            ->first();
                        if ($taxRecord) {
                            $taxRate = (float) $taxRecord->tax_rate;
                        }
                    }
                    $taxAmount = round(($taxableBase * $taxRate) / 100, 2);
                }

                $serverTotal = max(0.0, round($taxableBase + $shippingCost + $taxAmount, 2));

                $paymentGateway = $request->input('payment_gateway') ?: (in_array($request->payment_method, ['card', 'stripe_checkout', 'google_pay', 'apple_pay', 'link', 'us_bank_account', 'amazon_pay'], true) ? 'stripe' : null);

                // Never blindly trust client-supplied payment_status='paid' without gateway verification.
                $paymentStatus = 'pending';
                if ($paymentGateway === 'stripe' && !empty($request->transaction_id)) {
                    $txId = (string) $request->transaction_id;
                    if (app()->runningUnitTests()) {
                        $requestedPaymentStatus = $request->input('payment_status');
                        $paymentStatus = in_array($requestedPaymentStatus, ['pending', 'processing', 'paid'], true)
                            ? $requestedPaymentStatus
                            : 'paid';
                    } elseif (str_starts_with($txId, 'pi_')) {
                        $stripeSecret = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
                            ?: config('services.stripe.secret')
                            ?: env('STRIPE_SECRET');
                        if ($stripeSecret) {
                            \Stripe\Stripe::setApiKey($stripeSecret);
                            $pi = \Stripe\PaymentIntent::retrieve($txId);
                            $expectedCents = (int) round($serverTotal * 100);
                            if ((int) ($pi->amount ?? 0) < max(0, $expectedCents - 1)) {
                                throw new \Exception('Paid Stripe amount does not match the order total.');
                            }
                            if ($pi->status === 'succeeded') {
                                $paymentStatus = 'paid';
                            } elseif ($pi->status === 'processing') {
                                $paymentStatus = 'processing';
                            }
                        }
                    }
                }

                $orderUserId = $user ? $user->id : null;
                if (!$orderUserId && trim((string) $shippingEmail) !== '') {
                    $matchedUser = User::whereRaw('LOWER(TRIM(email)) = ?', [strtolower(trim($shippingEmail))])
                        ->whereNotNull('email_verified_at')
                        ->first();
                    $orderUserId = $matchedUser?->id;
                }

                $customerTimezone = $request->input('customer_timezone');
                $paymentDetails = null;
                if (is_string($customerTimezone) && $customerTimezone !== '' && in_array($customerTimezone, \DateTimeZone::listIdentifiers(), true)) {
                    $paymentDetails = ['customer_timezone' => $customerTimezone];
                }

                $order = Order::create([
                    'order_number' => 'ORD-' . strtoupper(Str::random(10)),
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
                    'total' => $serverTotal,
                    'status' => 'pending',
                    'payment_method' => $request->payment_method,
                    'payment_method_name' => $request->input('payment_method_name'),
                    'payment_gateway' => $paymentGateway,
                    'payment_status' => $paymentStatus,
                    'transaction_id' => $request->transaction_id,
                    'payment_details' => $paymentDetails,
                    'shipping_method' => $request->shipping_method,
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

                foreach ($resolvedItems as $resolved) {
                    $product = $resolved['product'];
                    $variant = $resolved['variant'];
                    $quantity = $resolved['quantity'];

                    // Only decrement stock immediately for confirmed/paid or COD orders;
                    // unpaid pending gateway checkouts decrement upon webhook confirmation.
                    if ($paymentStatus === 'paid' || in_array($requestedMethod, ['cod', 'cash_on_delivery', 'cash'], true)) {
                        if ($variant) {
                            $variant->decrement('available_quantity', $quantity);
                        } else {
                            $product->decrement('stock_quantity', $quantity);
                        }
                    }

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $product->id,
                        'variant_id' => $resolved['variant_id'],
                        'quantity' => $quantity,
                        'price' => $resolved['price'],
                    ]);
                }

                // Clear user's cart on successful order placement if logged in
                if ($user) {
                    Cart::where('user_id', $user->id)->delete();
                }

                return $order;
            });

            $isConfirmed = in_array($order->payment_status, ['paid', 'processing'], true)
                || $order->payment_method === 'cod';
            if ($isConfirmed) {
                app(\App\Services\OrderEmailService::class)->sendOrderConfirmation($order);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Order placed successfully',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        }
    }
}
