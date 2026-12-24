<?php

namespace App\Http\Controllers\Gateways;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use App\Services\TenantDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ZsiPayController extends Controller
{
    /**
     * Resolve the payable order from server-side data only. Both order_id and
     * order_number must match the same row (order_number is the guest's proof
     * of ownership; this route is public for guest checkout). A logged-in user
     * may only pay their own order. Returns [Order|null, JsonResponse|null].
     */
    private function resolvePayableOrder(Request $request): array
    {
        $orderId = $request->input('order_id');
        $orderNumber = $request->input('order_number');
        if (!$orderId || !$orderNumber) {
            return [null, response()->json(['success' => false, 'message' => 'order_id and order_number are required.'], 422)];
        }

        $order = \App\Models\Order::where('id', $orderId)
            ->where('order_number', $orderNumber)
            ->first();
        $user = auth('api')->user() ?? Auth::user();
        if (!$order || ($user && $order->user_id && (int) $order->user_id !== (int) $user->id)) {
            return [null, response()->json(['success' => false, 'message' => 'Order not found.'], 404)];
        }
        if (!in_array($order->payment_status, ['pending', 'unpaid'], true)) {
            return [null, response()->json(['success' => false, 'message' => 'Order is not awaiting payment.'], 409)];
        }
        $orderState = strtolower((string) ($order->delivery_status ?: $order->status));
        if (in_array($orderState, ['cancelled', 'canceled', 'returned', 'refunded'], true)
            || in_array(strtolower((string) $order->payment_method), ['cod', 'cash_on_delivery', 'cash'], true)) {
            return [null, response()->json(['success' => false, 'message' => 'Order is not awaiting payment.'], 409)];
        }

        return [$order, null];
    }

    /**
     * Extract the amount actually paid (whole USD) from a ZSI webhook payload
     * or verify response. metadata.* is deliberately NOT read: it is our own
     * echo, not proof of payment. Returns null when no amount field is present
     * (caller must fail closed). NOTE: confirm the real field name/unit from a
     * sandbox payload before deploy; if ZSI sends cents, divide by 100 here.
     */
    private function extractZsiPaidAmount(array $data, array $payload): ?float
    {
        foreach (['amount', 'total', 'total_amount', 'paid_amount'] as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                return (float) $data[$key];
            }
            if (isset($payload[$key]) && is_numeric($payload[$key])) {
                return (float) $payload[$key];
            }
        }
        if (isset($data['payment']['amount']) && is_numeric($data['payment']['amount'])) {
            return (float) $data['payment']['amount'];
        }
        $items = $data['items'] ?? $payload['items'] ?? null;
        if (is_array($items) && !empty($items)) {
            $sum = 0.0;
            foreach ($items as $item) {
                if (!isset($item['price']) || !is_numeric($item['price'])) {
                    return null;
                }
                $sum += (float) $item['price'] * max(1, (int) ($item['quantity'] ?? 1));
            }
            return $sum;
        }
        return null;
    }

    /**
     * H3/M12: mark a ZSI order paid exactly once, deducting stock in the
     * same locked transition. Amount must ALREADY be verified by caller.
     *
     * @return string 'transitioned'|'already_paid'|'blocked_cancelled'
     */
    private function markZsiOrderPaid(\App\Models\Order $order, ?string $transactionId, array $detailPatch): string
    {
        $result = 'already_paid';
        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $transactionId, $detailPatch, &$result) {
            $locked = \App\Models\Order::whereKey($order->id)->lockForUpdate()->first();
            if (!$locked) {
                return;
            }

            // M12: never resurrect a cancelled/refunded order on payment.
            $orderState = strtolower((string) ($locked->delivery_status ?: $locked->status));
            if (in_array($orderState, ['cancelled', 'refunded'], true)
                || in_array(strtolower((string) $locked->payment_status), ['refunded', 'partially_refunded'], true)) {
                $details = is_array($locked->payment_details) ? $locked->payment_details : [];
                if (empty($details['refund_needed']) && !\App\Services\OrderRefundService::isSettled($details, $transactionId)) {
                    $details['refund_needed'] = [
                        'amount' => (float) $locked->total,
                        'currency' => 'USD',
                        'transaction_id' => $transactionId,
                        'reason' => 'payment_received_for_cancelled_order',
                        'source' => 'zsi_pay',
                        'flagged_at' => now()->toIso8601String(),
                    ];
                    $locked->update(['payment_details' => $details]);
                }
                \Illuminate\Support\Facades\Log::error('ZSI payment received for cancelled/refunded order: refund needed, order NOT resurrected', [
                    'order_id' => $locked->id,
                    'order_number' => $locked->order_number,
                    'transaction_id' => $transactionId,
                ]);
                $result = 'blocked_cancelled';
                return;
            }

            if ($locked->payment_status === 'paid') {
                // Self-heal legacy ZSI orders paid before stock deduction existed.
                if (!$locked->stock_deducted && !$locked->restocked_at) {
                    app(\App\Services\OrderStockService::class)->deductOnce($locked);
                    \Illuminate\Support\Facades\Log::warning('ZSI duplicate webhook: deducted stock for legacy paid order', [
                        'order_id' => $locked->id,
                        'order_number' => $locked->order_number,
                    ]);
                }
                $result = 'already_paid';
                return;
            }

            $locked->update([
                'payment_status' => 'paid',
                'status' => 'processing',
                'delivery_status' => 'processing',
                'transaction_id' => $transactionId ?: $locked->transaction_id,
                'payment_details' => array_merge(
                    is_array($locked->payment_details) ? $locked->payment_details : [],
                    $detailPatch
                ),
            ]);

            // H3: deduct stock exactly once, inside the paid transition.
            app(\App\Services\OrderStockService::class)->deductOnce($locked);
            $order->refresh();
            $result = 'transitioned';
        });
        return $result;
    }

    /**
     * Resolve the clean payments endpoint (guarantees ending in /v1/payments)
     */
    private function resolvePaymentsEndpoint(array $settings, ?string $overrideUrl = null): string
    {
        $raw = trim($overrideUrl ?: ($settings['zsi_pay_base_url'] ?? env('NEXT_PUBLIC_ZSI_PAY_BASE_URL', 'https://api-pay.zsi.ai/v1/payments')));
        if (empty($raw)) {
            return 'https://api-pay.zsi.ai/v1/payments';
        }
        $trimmed = rtrim($raw, '/');
        if (str_ends_with($trimmed, '/v1/payments')) {
            return $trimmed;
        }
        return $trimmed . '/v1/payments';
    }

    /**
     * Resolve the clean server root URL (e.g. https://api-pay.zsi.ai or http://localhost:5000) for legacy fallbacks
     */
    private function resolveServerBase(array $settings, ?string $overrideUrl = null): string
    {
        $endpoint = $this->resolvePaymentsEndpoint($settings, $overrideUrl);
        $parsed = parse_url($endpoint);
        if (!empty($parsed['scheme']) && !empty($parsed['host'])) {
            $port = !empty($parsed['port']) ? ':' . $parsed['port'] : '';
            return rtrim($parsed['scheme'] . '://' . $parsed['host'] . $port, '/');
        }
        return 'https://api-pay.zsi.ai';
    }

    /**
     * Create a Golden Mark / ZSI Pay Checkout Session & URL.
     * Uses the latest /v1/payments endpoint from zsi-pay-server.
     */
    public function checkout(Request $request)
    {
        try {
            // Load ZSI Pay Gateway settings dynamically from site_settings DB table
            $settings = SiteSetting::where('group', 'payments')
                ->where('key', 'like', 'zsi_pay_%')
                ->pluck('value', 'key')
                ->toArray();

            $enabled = filter_var($settings['zsi_pay_enabled'] ?? '0', FILTER_VALIDATE_BOOLEAN) || ($settings['zsi_pay_enabled'] ?? '0') === '1';

            if (!$enabled) {
                return response()->json([
                    'success' => false,
                    'message' => 'ZSI Pay is currently disabled.'
                ], 400);
            }

            $apiKey = trim((string) ($settings['zsi_pay_api_key'] ?? ''));
            $apiSecret = trim((string) ($settings['zsi_pay_api_secret'] ?? ''));

            if (empty($apiKey) || empty($apiSecret)) {
                return response()->json([
                    'success' => false,
                    'message' => 'ZSI Pay API credentials (API Key & Secret Key) are missing in payment settings.'
                ], 400);
            }

            [$order, $error] = $this->resolvePayableOrder($request);
            if ($error) {
                return $error;
            }

            $orderId = $order->id;
            $orderNumber = $order->order_number;
            $customerEmail = $order->shipping_email ?: $request->input('customer_email', 'guest@goldenmark.com');

            // Amount comes only from the server-computed order total
            // (subtotal - coupon discount + shipping + tax, set in placeOrder).
            // Client-sent total/subtotal/shipping/tax/discount/items are ignored.
            // ZSI /v1/payments schema: item price is an integer (whole USD). A
            // total with cents cannot be charged exactly, and rounding would take
            // a different amount than the shopper was shown, so refuse it.
            $totalCents = (int) round((float) $order->total * 100);
            if ($totalCents < 100 || $totalCents % 100 !== 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'ZSI Pay can only charge whole-dollar totals. Please choose another payment method for this order.',
                ], 422);
            }
            $targetIntTotal = intdiv($totalCents, 100);
            $v1Items = [[
                'id' => (string) $order->id,
                'name' => 'Order ' . $orderNumber,
                'quantity' => 1,
                'price' => $targetIntTotal,
            ]];

            $clientOrigin = \App\Support\SafeUrl::orFallback($request->header('origin'), config('app.frontend_url', 'http://localhost:3000'), $request);
            $successUrl = \App\Support\SafeUrl::orFallback($request->input('success_url'),
                rtrim($clientOrigin, '/') . '/checkout/success?merchant_transaction_id=' . urlencode((string)$orderNumber) . '&provider=zsipay', $request);
            $cancelUrl = \App\Support\SafeUrl::orFallback($request->input('cancel_url'),
                rtrim($clientOrigin, '/') . '/checkout?cancelled=1', $request);

            // Metadata is built server-side; client metadata is never trusted
            // (it could otherwise point the webhook at a different order).
            $tenantMeta = TenantDatabaseManager::metadataForCurrentTenant($request);
            $metadata = array_merge([
                'order_id' => (string) $orderId,
                'order_number' => (string) $orderNumber,
                'merchant_transaction_id' => (string) $orderNumber,
                'subtotal' => (float) $order->subtotal,
                'shipping' => (float) $order->shipping_cost,
                'tax' => (float) $order->tax,
                'discount' => (float) $order->discount,
                'total' => (float) $order->total,
                'currency' => 'USD',
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ], $tenantMeta);

            $headers = [
                'x-zsi-api-key' => $apiKey,
                'x-zsi-api-secret' => $apiSecret,
                'api_key' => $apiKey,
                'api_secret' => $apiSecret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ];

            $payServerBase = $this->resolveServerBase($settings, null);
            $v1PaymentsUrl = $this->resolvePaymentsEndpoint($settings, null);

            // PRIMARY SYSTEM (LATEST SYSTEM ADDED IN ZSI-PAY-SERVER): POST /v1/payments
            $v1PaymentsPayload = [
                'customer_email' => (string) $customerEmail,
                'success_url' => (string) $successUrl,
                'cancel_url' => (string) $cancelUrl,
                'merchant_transaction_id' => (string) $orderNumber,
                'items' => $v1Items,
                'metadata' => $metadata,
            ];
            Log::info("ZSI Pay Checkout Requesting /v1/payments: ", [
                'url' => $v1PaymentsUrl,
                'payload' => $v1PaymentsPayload
            ]);

            $response = Http::withHeaders($headers)->post($v1PaymentsUrl, $v1PaymentsPayload);
            $responseData = $response->json();

            Log::info("ZSI Pay /v1/payments Response status {$response->status()}: ", ['response' => $responseData]);

            $checkoutUrl = $responseData['data']['payment_url']
                ?? $responseData['data']['checkout_url']
                ?? $responseData['data']['url']
                ?? $responseData['payment_url']
                ?? $responseData['checkout_url']
                ?? $responseData['url']
                ?? null;

            $trackingId = $responseData['data']['tracking_id'] ?? null;
            $merchantTxId = $responseData['data']['merchant_transaction_id'] ?? $orderNumber;

            // SECONDARY FALLBACK (LEGACY SYSTEM): If /v1/payments failed, attempt legacy /api/v1/pay
            if (!$checkoutUrl || !$response->successful()) {
                Log::warning("ZSI Pay /v1/payments did not return checkout URL, attempting legacy /api/v1/pay fallback...");

                $legacyPayload = [
                    'currency' => 'USD',
                    'customer_email' => (string) $customerEmail,
                    'items' => $v1Items,
                    'metadata' => $metadata,
                ];

                $legacyResponse = Http::withHeaders($headers)->post($payServerBase . '/api/v1/pay', $legacyPayload);
                $legacyData = $legacyResponse->json();

                if ($legacyResponse->successful()) {
                    $checkoutUrl = $legacyData['data']['checkout_url']
                        ?? $legacyData['data']['payment_url']
                        ?? $legacyData['data']['url']
                        ?? $legacyData['checkout_url']
                        ?? $legacyData['payment_url']
                        ?? null;
                    if ($checkoutUrl) {
                        $responseData = $legacyData;
                    }
                }
            }

            if ($checkoutUrl) {
                // Link order transaction ID if order exists
                if ($orderId || $orderNumber) {
                    \App\Models\Order::where(function ($q) use ($orderId, $orderNumber) {
                        if ($orderId) $q->where('id', $orderId);
                        if ($orderNumber) $q->orWhere('order_number', $orderNumber);
                    })->update([
                        'transaction_id' => $trackingId ?: $orderNumber,
                    ]);
                }

                return response()->json([
                    'success' => true,
                    'url' => $checkoutUrl,
                    'payment_url' => $checkoutUrl,
                    'checkout_url' => $checkoutUrl,
                    'tracking_id' => $trackingId,
                    'merchant_transaction_id' => $merchantTxId,
                    'data' => [
                        'url' => $checkoutUrl,
                        'payment_url' => $checkoutUrl,
                        'checkout_url' => $checkoutUrl,
                        'tracking_id' => $trackingId,
                        'merchant_transaction_id' => $merchantTxId,
                    ]
                ]);
            }

            $errorMessage = $responseData['message'] ?? $responseData['error'] ?? 'Failed to initialize ZSI Pay checkout URL.';
            Log::error("ZSI Pay Checkout API Error: ", ['status' => $response->status(), 'response' => $responseData]);

            return response()->json([
                'success' => false,
                'message' => $errorMessage
            ], $response->status() >= 400 ? $response->status() : 400);

        } catch (\Exception $e) {
            Log::error("ZSI Pay Checkout Exception: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error initializing ZSI Pay payment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Webhook Handler for ZSI Pay Gateway callbacks.
     */
    public function webhook(Request $request)
    {
        $payload = $request->all();

        // Switch to the originating tenant DB from webhook metadata before any DB queries
        $tenantMeta = TenantDatabaseManager::extractTenantMetadataFromPayload($payload);
        $switched = TenantDatabaseManager::switchByDomainOrDatabase(
            $tenantMeta['tenant_domain'],
            $tenantMeta['tenant_db']
        );

        // Verify ZSI Pay webhook HMAC-SHA256 signature when secret is configured (or fail closed in production)
        $webhookSecret = \App\Models\SiteSetting::where('key', 'zsi_pay_webhook_secret')->value('value')
            ?: env('ZSI_PAY_WEBHOOK_SECRET');
        $providedSignature = $request->header('X-ZSI-Signature')
            ?? $request->header('X-Webhook-Signature')
            ?? $request->header('X-Signature');

        if (!empty($webhookSecret)) {
            if (empty($providedSignature)) {
                Log::warning('ZSI Pay Webhook rejected: missing signature header');
                return response()->json(['success' => false, 'message' => 'Missing webhook signature'], 401);
            }
            $normalizedSig = preg_replace('/^sha256=/i', '', trim((string) $providedSignature));
            $expectedSig = hash_hmac('sha256', $request->getContent(), (string) $webhookSecret);
            if (!hash_equals($expectedSig, $normalizedSig)) {
                Log::warning('ZSI Pay Webhook rejected: invalid signature');
                return response()->json(['success' => false, 'message' => 'Invalid webhook signature'], 401);
            }
        } elseif (app()->environment('production')) {
            Log::error('ZSI Pay Webhook rejected: zsi_pay_webhook_secret is not configured in production');
            return response()->json(['success' => false, 'message' => 'Webhook secret not configured'], 500);
        }

        Log::info("ZSI Pay Webhook Received: ", [
            'tenant_domain' => $tenantMeta['tenant_domain'],
            'tenant_db_requested' => $tenantMeta['tenant_db'],
            'tenant_switched' => $switched,
            'active_db' => TenantDatabaseManager::currentDatabase(),
            'payload' => $payload,
        ]);

        try {
            $eventType = $payload['type'] ?? $request->input('event_type') ?? null;
            $data = $payload['data'] ?? [];
            $paymentStatus = strtolower($data['payment_status'] ?? $data['status'] ?? $payload['payment_status'] ?? '');

            $metadata = $data['metadata'] ?? $payload['metadata'] ?? [];
            $orderId = $metadata['order_id'] ?? $payload['order_id'] ?? null;
            $orderNumber = $metadata['order_number'] ?? $data['merchant_transaction_id'] ?? $payload['order_number'] ?? $payload['merchant_transaction_id'] ?? null;
            $transactionId = $data['provider_transaction_id'] 
                ?? $data['tracking_id'] 
                ?? $data['session_token'] 
                ?? $data['session_id'] 
                ?? $data['invoice_id'] 
                ?? null;

            if (!$orderId && !$orderNumber) {
                Log::warning("ZSI Pay Webhook Missing Order Identifiers in metadata.");
                return response()->json(['success' => false, 'message' => 'Missing order identifiers'], 400);
            }

            // Find matching Order safely without cross-tenant ID collision:
            // Prefer order_number (globally random/unique) over numeric auto-increment id.
            $order = null;
            if ($orderNumber) {
                if ($orderId) {
                    $order = \App\Models\Order::where('id', $orderId)
                        ->where('order_number', $orderNumber)
                        ->first();
                }
                if (!$order) {
                    $order = \App\Models\Order::where('order_number', $orderNumber)->first();
                }
            } elseif ($orderId) {
                $order = \App\Models\Order::where('id', $orderId)->first();
            }

            if (!$order) {
                Log::warning("ZSI Pay Webhook: Order not found for order_id: {$orderId}, order_number: {$orderNumber}");
                return response()->json(['success' => false, 'message' => 'Order not found'], 404);
            }

            // Check if event is payment.succeeded or merchant.payment.succeeded or paymentStatus is succeeded/paid/completed
            $isSuccessEvent = in_array($eventType, ['payment.succeeded', 'merchant.payment.succeeded']) ||
                              in_array($paymentStatus, ['succeeded', 'paid', 'completed']);

            if ($isSuccessEvent) {
                // Paid amount must cover the server order total. ZSI charges whole
                // USD (see checkout), so the expected amount is the rounded total.
                // Fail closed when the payload carries no amount field at all.
                $paidAmount = $this->extractZsiPaidAmount($data, $payload);
                $expectedAmount = (int) round((float) $order->total);
                $paidCurrency = strtoupper((string) ($data['currency'] ?? $payload['currency'] ?? 'USD'));
                if ($paidAmount === null || $paidAmount < $expectedAmount || $paidCurrency !== 'USD') {
                    Log::error('ZSI Pay Webhook amount mismatch: order NOT marked paid', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'expected_amount' => $expectedAmount,
                        'paid_amount' => $paidAmount,
                        'currency' => $paidCurrency,
                    ]);
                    // 200 ack: retrying the same payload cannot change the amount.
                    return response()->json([
                        'success' => false,
                        'message' => 'Paid amount does not match order total',
                    ]);
                }

                $transition = $this->markZsiOrderPaid(
                    $order,
                    $transactionId ?: ($order->transaction_id ?: $orderNumber),
                    [
                        'zsi_pay_webhook_event' => $eventType,
                        'zsi_pay_session_id' => $data['session_id'] ?? null,
                        'zsi_pay_tracking_id' => $data['tracking_id'] ?? null,
                        'zsi_pay_merchant_tx_id' => $orderNumber,
                        'paid_at' => $data['paid_at'] ?? now()->toIso8601String(),
                    ]
                );

                if ($transition === 'blocked_cancelled') {
                    // 200 ack: retrying cannot un-cancel the order.
                    return response()->json([
                        'success' => true,
                        'message' => 'Order is cancelled; payment flagged for refund',
                    ]);
                }
                if ($transition === 'already_paid') {
                    return response()->json([
                        'success' => true,
                        'message' => 'Order already marked as paid',
                    ]);
                }

                // Create status history record if OrderStatusHistory exists
                if (class_exists(\App\Models\OrderStatusHistory::class)) {
                    try {
                        \App\Models\OrderStatusHistory::create([
                            'order_id' => $order->id,
                            'status' => 'processing',
                            'description' => 'Payment succeeded via ZSI Pay.'
                        ]);
                    } catch (\Exception $historyErr) {
                        Log::warning("Failed to create OrderStatusHistory: " . $historyErr->getMessage());
                    }
                }

                // Clear user cart if user_id is set
                if ($order->user_id) {
                    try {
                        \App\Models\Cart::where('user_id', $order->user_id)->delete();
                        Log::info("Cart cleared for user_id {$order->user_id} via ZSI Pay webhook.");
                    } catch (\Exception $cartErr) {
                        Log::warning("Failed to clear cart: " . $cartErr->getMessage());
                    }
                }

                app(\App\Services\OrderEmailService::class)->sendOrderConfirmation($order);

                Log::info("Order #{$order->id} ({$order->order_number}) successfully marked as PAID via ZSI Pay Webhook!");

                return response()->json([
                    'success' => true,
                    'message' => 'Payment successfully recorded for Order #' . $order->order_number
                ]);
            }

            Log::info("ZSI Pay Webhook event '{$eventType}' / status '{$paymentStatus}' logged for Order #{$order->id}.");
            return response()->json(['success' => true, 'message' => 'Webhook logged']);

        } catch (\Exception $e) {
            Log::error("ZSI Pay Webhook Exception: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'success' => false,
                'message' => 'Error processing webhook: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify & track ZSI Pay session status by trackId or merchant_transaction_id.
     * Checks the latest /v1/payments/:merchant_transaction_id endpoint first.
     */
    public function verifySession(Request $request, $trackId)
    {
        try {
            Log::info("ZSI Pay verifySession requested for trackId: {$trackId}");

            $settings = SiteSetting::where('group', 'payments')
                ->where('key', 'like', 'zsi_pay_%')
                ->pluck('value', 'key')
                ->toArray();

            $payServerBase = $this->resolveServerBase($settings);
            $apiKey = trim($settings['zsi_pay_api_key'] ?? '');
            $apiSecret = trim($settings['zsi_pay_api_secret'] ?? '');

            $headers = [
                'Accept' => 'application/json',
                'x-zsi-api-key' => $apiKey,
                'x-zsi-api-secret' => $apiSecret,
                'api_key' => $apiKey,
                'api_secret' => $apiSecret,
            ];

            $responseData = null;
            $httpSuccess = false;
            $rawStatus = '';

            // Step 1: Check LATEST SYSTEM route: GET /v1/payments/:merchant_transaction_id
            $v1PaymentsGetUrl = $this->resolvePaymentsEndpoint($settings) . '/' . urlencode($trackId);
            try {
                $res = Http::withHeaders($headers)->get($v1PaymentsGetUrl);
                if ($res->successful()) {
                    $responseData = $res->json();
                    $httpSuccess = true;
                    $sessionData = $responseData['data'] ?? $responseData;
                    $rawStatus = strtolower($sessionData['status'] ?? $sessionData['payment_status'] ?? '');
                } else {
                    Log::warning("ZSI Pay /v1/payments GET status {$res->status()}: ", ['response' => $res->json()]);
                }
            } catch (\Exception $v1Err) {
                Log::warning("ZSI Pay /v1/payments GET exception: " . $v1Err->getMessage());
            }

            // Step 2: Fallback to LEGACY SYSTEM: GET /api/v1/session/track/:trackId
            if (!$httpSuccess || empty($rawStatus)) {
                $legacyEndpoints = [
                    $payServerBase . '/api/v1/session/track/' . urlencode($trackId),
                    $payServerBase . '/session/track/' . urlencode($trackId),
                ];

                foreach (array_unique($legacyEndpoints) as $endpoint) {
                    try {
                        $res = Http::withHeaders($headers)->get($endpoint);
                        if ($res->successful()) {
                            $responseData = $res->json();
                            $httpSuccess = true;
                            $sessionData = $responseData['data'] ?? $responseData;
                            $rawStatus = strtolower($sessionData['payment_status'] ?? $sessionData['status'] ?? $sessionData['state'] ?? '');
                            break;
                        }
                    } catch (\Exception $e) {
                        Log::warning("ZSI Pay legacy track exception on {$endpoint}: " . $e->getMessage());
                    }
                }
            }

            Log::info("ZSI Pay Track Final Result for {$trackId}:", ['httpSuccess' => $httpSuccess, 'status' => $rawStatus, 'data' => $responseData]);

            $sessionData = $responseData['data'] ?? $responseData ?? [];
            if (empty($rawStatus)) {
                $rawStatus = strtolower(
                    $sessionData['status'] ?? 
                    $sessionData['payment_status'] ?? 
                    $sessionData['state'] ?? 
                    ''
                );
            }

            $metadata = $sessionData['metadata'] ?? [];
            $orderId = $metadata['order_id'] ?? null; // Only trust ZSI session metadata
            $orderNumber = $metadata['order_number'] ?? $sessionData['merchant_transaction_id'] ?? null;

            // Find matching Order strictly from ZSI session metadata / transaction_id (no numeric id enumeration)
            $order = \App\Models\Order::where(function ($query) use ($orderId, $orderNumber, $trackId) {
                if ($orderId) {
                    $query->where('id', $orderId);
                }
                if ($orderNumber) {
                    $query->orWhere('order_number', $orderNumber);
                }
                $query->orWhere('transaction_id', $trackId);
                if (!is_numeric($trackId)) {
                    $query->orWhere('order_number', $trackId);
                }
            })->with(['items.product.images', 'items.variant'])->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'is_paid' => false,
                    'message' => 'Order not found for trackId: ' . $trackId
                ], 404);
            }

            $orderSummary = [
                'order_number' => $order->order_number,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'total' => $order->total,
            ];

            $isSuccessful = in_array($rawStatus, ['completed', 'succeeded', 'paid', 'success', 'approved']);
            $isFailed = in_array($rawStatus, ['failed', 'cancelled', 'canceled', 'declined', 'expired']);

            if ($isSuccessful) {
                if ($order->payment_status !== 'paid') {
                    $paidAmount = $this->extractZsiPaidAmount($sessionData, []);
                    $expectedAmount = (int) round((float) $order->total);
                    $paidCurrency = strtoupper((string) ($sessionData['currency'] ?? 'USD'));
                    if ($paidAmount === null || $paidAmount < $expectedAmount || $paidCurrency !== 'USD') {
                        Log::error('ZSI Pay verify amount mismatch: order NOT marked paid', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'expected_amount' => $expectedAmount,
                            'paid_amount' => $paidAmount,
                            'currency' => $paidCurrency,
                            'status' => $rawStatus,
                        ]);
                        return response()->json([
                            'success' => true,
                            'is_paid' => false,
                            'status' => $order->payment_status ?: 'pending',
                            'message' => 'Paid amount does not match order total.',
                            'order' => $orderSummary,
                        ]);
                    }
                }
                $transition = $this->markZsiOrderPaid(
                    $order,
                    $sessionData['tracking_id'] ?? $trackId,
                    [
                        'zsi_pay_track_id' => $trackId,
                        'verified_at' => now()->toIso8601String(),
                        'zsi_pay_status' => $rawStatus,
                        'provider' => $sessionData['payment']['provider'] ?? null,
                        'method' => $sessionData['payment']['method'] ?? null,
                    ]
                );
                if ($transition === 'blocked_cancelled') {
                    return response()->json([
                        'success' => true,
                        'is_paid' => false,
                        'status' => 'cancelled',
                        'message' => 'Order is cancelled; payment flagged for refund.',
                        'order' => $orderSummary,
                    ]);
                }
                if ($transition === 'transitioned') {

                    if (class_exists(\App\Models\OrderStatusHistory::class)) {
                        try {
                            \App\Models\OrderStatusHistory::create([
                                'order_id' => $order->id,
                                'status' => 'processing',
                                'description' => 'Payment verified via ZSI Pay /v1/payments API.'
                            ]);
                        } catch (\Exception $e) {}
                    }

                    if ($order->user_id) {
                        try {
                            \App\Models\Cart::where('user_id', $order->user_id)->delete();
                        } catch (\Exception $e) {}
                    }

                    app(\App\Services\OrderEmailService::class)->sendOrderConfirmation($order);
                }

                return response()->json([
                    'success' => true,
                    'is_paid' => true,
                    'status' => 'paid',
                    'message' => 'Payment completed successfully.',
                    'order' => $orderSummary,
                ]);
            } elseif ($isFailed) {
                $belongsToSession = $order->transaction_id === $trackId
                    || ($orderNumber && $order->order_number === $orderNumber);
                if ($belongsToSession && $order->payment_status === 'pending') {
                    $order->update([
                        'payment_status' => 'failed',
                        'status' => 'cancelled',
                        'payment_details' => array_merge($order->payment_details ?? [], [
                            'zsi_pay_track_id' => $trackId,
                            'verified_at' => now()->toIso8601String(),
                            'zsi_pay_status' => $rawStatus,
                        ])
                    ]);
                }

                return response()->json([
                    'success' => true,
                    'is_paid' => false,
                    'status' => 'failed',
                    'message' => 'Payment was failed or cancelled by user.',
                    'order' => $orderSummary,
                ]);
            } else {
                // If API didn't return an explicit failed status, check order's current payment_status
                $isPaid = ($order->payment_status === 'paid');
                return response()->json([
                    'success' => true,
                    'is_paid' => $isPaid,
                    'status' => $order->payment_status ?: 'pending',
                    'message' => $isPaid ? 'Payment completed.' : 'Payment status: ' . ($rawStatus ?: $order->payment_status),
                    'order' => $orderSummary,
                ]);
            }

        } catch (\Exception $e) {
            Log::error("ZSI Pay verifySession Exception: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error verifying payment: ' . $e->getMessage()
            ], 500);
        }
    }
}
