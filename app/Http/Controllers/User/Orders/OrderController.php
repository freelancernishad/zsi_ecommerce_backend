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
        $userEmail = strtolower(trim((string) ($user->email ?? '')));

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
            ->with(['items.product.images', 'items.variant'])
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
        $relations = ['items.product.images', 'items.variant', 'shippingAddress', 'statusHistories'];

        $order = null;

        // 1. Numeric ID lookup remains scoped to the authenticated user (plus guest orders)
        if (ctype_digit($cleanId)) {
            $numericQuery = Order::with($relations);
            if ($user) {
                $this->scopeOrdersToUser($numericQuery, $user, true);
            }
            $order = $numericQuery->where('id', (int) $cleanId)->first();
        }

        // 2. Lookup by order_number (case-insensitive) or gateway transaction/session IDs
        // without user scoping so email tracking links work even if logged into a different account.
        if (!$order) {
            $lowerId = strtolower($cleanId);
            $order = Order::with($relations)->where(function ($q) use ($cleanId, $lowerId) {
                $q->whereRaw('LOWER(order_number) = ?', [$lowerId])
                  ->orWhere('transaction_id', $cleanId)
                  ->orWhere('payment_details->zsi_pay_session_id', $cleanId)
                  ->orWhere('payment_details->zsi_pay_provider_tx_id', $cleanId);
            })->first();
        }

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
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
            $order = DB::transaction(function () use ($request, $user) {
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

                $taxAmount = (float) ($request->tax ?? 0);
                $taxRate = (float) ($request->tax_rate ?? 0);
                $taxDetails = $request->tax_details ?? null;

                if ($taxAmount > 0 && $taxRate == 0 && $request->subtotal > 0) {
                    $subtotalAfterDiscount = max(0.01, $request->subtotal - ($request->discount ?? 0));
                    $taxRate = round(($taxAmount / $subtotalAfterDiscount) * 100, 4);
                }

                if ($taxAmount === null || $taxAmount === '') {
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
                    $stripeService = app(\App\Services\Gateways\StripeService::class);
                    $taxableSubtotal = 0;
                    if (!empty($request->items)) {
                        foreach ($request->items as $item) {
                            $pId = $item['product_id'] ?? null;
                            if ($stripeService->isProductTaxable($pId, $item)) {
                                $price = (float) ($item['price'] ?? 0);
                                $qty = (int) ($item['quantity'] ?? 1);
                                $taxableSubtotal += ($price * $qty);
                            }
                        }
                    } else {
                        $taxableSubtotal = max(0, $request->subtotal - ($request->discount ?? 0));
                    }
                    $taxAmount = round(($taxableSubtotal * $taxRate) / 100, 2);
                }

                $requestedPaymentStatus = $request->input('payment_status');
                $paymentStatus = in_array($requestedPaymentStatus, ['pending', 'processing', 'paid'], true)
                    ? $requestedPaymentStatus
                    : ($request->transaction_id ? 'paid' : 'pending');

                $paymentGateway = $request->input('payment_gateway') ?: (in_array($request->payment_method, ['card', 'stripe_checkout', 'google_pay', 'apple_pay', 'link', 'us_bank_account', 'amazon_pay'], true) ? 'stripe' : null);

                $orderUserId = $user ? $user->id : null;
                if (!$orderUserId && trim((string) $shippingEmail) !== '') {
                    $matchedUser = User::whereRaw('LOWER(TRIM(email)) = ?', [strtolower(trim($shippingEmail))])->first();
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
                    'original_subtotal' => $request->original_subtotal,
                    'subtotal' => $request->subtotal,
                    'discount' => $request->discount ?? 0,
                    'coupon_code' => $request->coupon_code,
                    'coupon_type' => $request->coupon_type,
                    'coupon_value' => $request->coupon_value,
                    'tax' => $taxAmount,
                    'tax_rate' => $taxRate,
                    'tax_details' => $taxDetails,
                    'shipping_cost' => $request->shipping_cost ?? 0,
                    'total' => $request->total,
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

                foreach ($request->items as $item) {
                    $product = Product::findOrFail($item['product_id']);
                    $quantity = $item['quantity'];

                    if (isset($item['variant_id']) && $item['variant_id']) {
                        $variant = ProductVariant::findOrFail($item['variant_id']);
                        if (!$product->continue_selling) {
                            if ($variant->available_quantity < $quantity) {
                                throw new \Exception("Product variant '{$variant->combination_label}' is out of stock or does not have enough quantity.");
                            }
                        }
                        $variant->decrement('available_quantity', $quantity);
                    } else {
                        if (!$product->continue_selling) {
                            if ($product->stock_quantity < $quantity) {
                                throw new \Exception("Product '{$product->name}' is out of stock or does not have enough quantity.");
                            }
                        }
                        $product->decrement('stock_quantity', $quantity);
                    }

                    $price = $item['price'] ?? $product->price;

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $product->id,
                        'variant_id' => $item['variant_id'] ?? null,
                        'quantity' => $quantity,
                        'price' => $price,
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
