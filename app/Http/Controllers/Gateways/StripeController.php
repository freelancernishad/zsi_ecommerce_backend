<?php

namespace App\Http\Controllers\Gateways;

use App\Http\Controllers\Controller;
use App\Services\Gateways\StripeService;
use App\Services\TenantDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\UserPaymentMethod;

class StripeController extends Controller
{
    protected $stripeService;

    public function __construct(StripeService $stripeService)
    {
        $this->stripeService = $stripeService;
    }

    protected function resolveAuthenticatedUser()
    {
        return auth('user')->user() ?? auth('api')->user() ?? Auth::user();
    }

    /**
     * Resolve the payable order for a gateway session from server-side data only.
     *
     * Both order_id and order_number must be sent and must match the same row:
     * order_number (ORD- + 10 random chars, generated in placeOrder) is the
     * guest's proof of ownership, since these routes are public for guest
     * checkout. A logged-in user may only pay their own order. Returns
     * [Order|null, JsonResponse|null] — exactly one element is non-null.
     */
    private function resolvePayableOrder(Request $request, $user): array
    {
        $orderId = $request->input('order_id');
        $orderNumber = $request->input('order_number');
        if (!$orderId || !$orderNumber) {
            return [null, response()->json(['error' => 'order_id and order_number are required.'], 422)];
        }

        $order = \App\Models\Order::where('id', $orderId)
            ->where('order_number', $orderNumber)
            ->first();
        if (!$order || ($user && $order->user_id && (int) $order->user_id !== (int) $user->id)) {
            return [null, response()->json(['error' => 'Order not found.'], 404)];
        }
        // 'failed' = the last card was declined; the customer may try again.
        if (!in_array($order->payment_status, ['pending', 'unpaid', 'failed'], true)) {
            return [null, response()->json(['error' => 'Order is not awaiting payment.'], 409)];
        }
        // Cancelled/returned/refunded orders and COD orders (paid on
        // delivery) must never get a fresh Stripe charge.
        $orderState = strtolower((string) ($order->delivery_status ?: $order->status));
        if (in_array($orderState, ['cancelled', 'canceled', 'returned', 'refunded'], true)
            || in_array(strtolower((string) $order->status), ['cancelled', 'canceled', 'returned', 'refunded'], true)) {
            return [null, response()->json(['error' => 'Order is not awaiting payment.'], 409)];
        }
        if (in_array(strtolower((string) $order->payment_method), ['cod', 'cash_on_delivery', 'cash'], true)) {
            return [null, response()->json(['error' => 'This order is cash on delivery.'], 409)];
        }

        return [$order, null];
    }

    /**
     * Create a Checkout Session.
     */
    public function checkout(Request $request)
    {
        $user = auth('api')->user() ?? Auth::user();
        [$order, $error] = $this->resolvePayableOrder($request, $user);
        if ($error) {
            return $error;
        }

        // Amount comes only from the server-computed order total
        // (subtotal - coupon discount + shipping + tax, set in placeOrder).
        // Client-sent items/shipping_cost/tax/discount are ignored entirely.
        $amountCents = (int) round(((float) $order->total) * 100);
        if ($amountCents < 50) {
            return response()->json(['error' => 'Order total is below the minimum chargeable amount.'], 422);
        }
        $items = [[
            'price_data' => [
                'currency' => 'usd',
                'product_data' => [
                    'name' => 'Order ' . $order->order_number,
                ],
                'unit_amount' => $amountCents,
            ],
            'quantity' => 1,
        ]];

        $successUrl = \App\Support\SafeUrl::orFallback($request->input('success_url'), url('/payment/success'), $request);
        $cancelUrl = \App\Support\SafeUrl::orFallback($request->input('cancel_url'), url('/payment/cancel'), $request);
        $saveCard = $request->boolean('save_card', false);

        // Metadata is built server-side; client metadata is never trusted
        // (it could otherwise point the webhook at a different order).
        $metadata = [
            'order_id' => (string) $order->id,
            'order_number' => (string) $order->order_number,
            'email' => (string) ($order->shipping_email ?? ''),
            'name' => trim(($order->shipping_first_name ?? '') . ' ' . ($order->shipping_last_name ?? '')),
        ];
        if ($user) {
            $metadata['user_id'] = (string) $user->id;
        }
        $metadata = array_merge($metadata, TenantDatabaseManager::metadataForCurrentTenant($request));

        // Coupon discount is already inside the order total; a Stripe
        // promotion code must not reduce amount_total below the order total.
        $extraParams = ['allow_promotion_codes' => false];

        try {
            $session = $this->stripeService->createCheckoutSession($user, $items, $successUrl, $cancelUrl, $saveCard, $metadata, $extraParams);
            return response()->json(['id' => $session->id, 'url' => $session->url]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Create a Subscription Session.
     */
    public function subscribe(Request $request)
    {
        $user = Auth::user();
        $priceId = $request->input('price_id');
        $successUrl = \App\Support\SafeUrl::orFallback($request->input('success_url'), url('/success'), $request);
        $cancelUrl = \App\Support\SafeUrl::orFallback($request->input('cancel_url'), url('/cancel'), $request);

        $metadata = TenantDatabaseManager::metadataForCurrentTenant($request);

        try {
            if ($priceId) {
                $session = $this->stripeService->createSubscriptionSession($user, $priceId, $successUrl, $cancelUrl, $metadata);
            } else {
                // If no price_id, use custom dynamic price parameters
                $priceData = [
                    'amount' => $request->input('amount'),
                    'currency' => $request->input('currency', 'usd'),
                    'interval' => $request->input('interval', 'month'), // day, week, month, year
                    'interval_count' => $request->input('interval_count', 1),
                    'product_name' => $request->input('product_name', 'Subscription Plan'),
                    'duration_in_months' => $request->input('duration_in_months'), // e.g. 8 for 8 months
                ];
                $session = $this->stripeService->createCustomSubscriptionSession($user, $priceData, $successUrl, $cancelUrl, $metadata);
            }
            return response()->json(['id' => $session->id, 'url' => $session->url]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Cancel a Subscription.
     */
    public function cancelSubscription(Request $request)
    {
        $user = $this->resolveAuthenticatedUser();
        $subscriptionId = (string) $request->input('subscription_id');

        try {
            $sub = \Stripe\Subscription::retrieve($subscriptionId);
            if (!$user || !$user->stripe_id || $sub->customer !== $user->stripe_id) {
                return response()->json(['error' => 'Not allowed'], 403);
            }
            $this->stripeService->cancelSubscription($subscriptionId);
            return response()->json(['message' => 'Subscription canceled successfully']);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Create a Payment Intent.
     */
    public function paymentIntent(Request $request)
    {
        $user = $this->resolveAuthenticatedUser();
        [$order, $error] = $this->resolvePayableOrder($request, $user);
        if ($error) {
            return $error;
        }

        // Amount/currency come only from the server-computed order total.
        // Client-sent amount/currency/metadata are ignored entirely.
        $amount = (int) round(((float) $order->total) * 100);
        if ($amount < 50) {
            return response()->json(['error' => 'Order total is below the minimum chargeable amount.'], 422);
        }
        $currency = 'usd';
        $metadata = [
            'order_id' => (string) $order->id,
            'order_number' => (string) $order->order_number,
            'email' => (string) ($order->shipping_email ?? ''),
            'name' => trim(($order->shipping_first_name ?? '') . ' ' . ($order->shipping_last_name ?? '')),
        ];
        if ($user) {
            $metadata['user_id'] = (string) $user->id;
        }
        $metadata = array_merge($metadata, TenantDatabaseManager::metadataForCurrentTenant($request));
        $successUrl = $request->input('success_url', url('/payment/success'));
        $saveCard = $request->boolean('save_card', false);
        $paymentMethodId = $request->input('payment_method_id');

        try {
            $intent = $this->stripeService->createPaymentIntent($user, $amount, $currency, $metadata, $saveCard, $paymentMethodId);
            return response()->json([
                'client_secret' => $intent->client_secret,
                'payment_intent_id' => $intent->id,
                'success_url' => $successUrl
            ]);
        } catch (\Exception $e) {
            if ($paymentMethodId && (str_contains($e->getMessage(), 'No such payment_method') || str_contains($e->getMessage(), 'resource_missing'))) {
                UserPaymentMethod::where('stripe_payment_method_id', $paymentMethodId)
                    ->where('user_id', $user->id)
                    ->delete();
                return response()->json([
                    'error' => 'The selected saved card is no longer valid for this Stripe account. Please re-enter your card details.'
                ], 400);
            }
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    public function updatePaymentIntent(Request $request)
    {
        $user = $this->resolveAuthenticatedUser();
        $id = (string) $request->input('payment_intent_id');
        // Whitelist only: arbitrary keys (metadata, payment_method,
        // setup_future_usage, ...) must never be client-controlled —
        // metadata in particular points the webhook at an order.
        $data = array_intersect_key((array) $request->input('data', []),
            array_flip(['description', 'receipt_email']));

        if (!$user || !str_starts_with($id, 'pi_')) {
            return response()->json(['error' => 'Not allowed'], 403);
        }

        try {
            $pi = \Stripe\PaymentIntent::retrieve($id);
            $ownsByCustomer = $user->stripe_id && !empty($pi->customer) && $pi->customer === $user->stripe_id;
            $ownsByMetadata = isset($pi->metadata->user_id) && (string) $pi->metadata->user_id === (string) $user->id;
            if (!$ownsByCustomer && !$ownsByMetadata) {
                return response()->json(['error' => 'Not allowed'], 403);
            }
            if (!empty($data)) {
                $this->stripeService->updatePaymentIntent($id, $data);
            }
            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Save a Card (Setup Intent).
     */
    public function saveCard(Request $request)
    {
        $user = $this->resolveAuthenticatedUser();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        try {
            $intent = $this->stripeService->createSetupIntent($user);
            return response()->json(['client_secret' => $intent->client_secret]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Confirm a saved card after Stripe setup success.
     */
    public function confirmSaveCard(Request $request)
    {
        $user = $this->resolveAuthenticatedUser();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);
        $setupIntentId = $request->input('setup_intent_id');

        if (!$setupIntentId) {
            return response()->json(['error' => 'Setup Intent ID is required'], 400);
        }

        try {
            // Use Stripe Service to sync the payment method to our DB synchronously
            $paymentMethod = $this->stripeService->syncPaymentMethodFromSetupIntent($user, $setupIntentId);
            return response()->json(['data' => $paymentMethod, 'message' => 'Card confirmed and saved successfully']);
        } catch (\DomainException $e) {
            return response()->json(['error' => 'Not allowed'], 403);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * List user's saved cards.
     */
    public function getCards()
    {
        $user = $this->resolveAuthenticatedUser();
        if (!$user) {
            return response()->json(['data' => []]);
        }

        $stripeEnabled = \App\Models\SiteSetting::where('key', 'stripe_enabled')->value('value');
        $secretKey = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret');

        $isConfigured = ($stripeEnabled === '1' || $stripeEnabled === 1 || $stripeEnabled === true || $stripeEnabled === 'true')
            && !empty($secretKey)
            && (str_starts_with($secretKey, 'sk_') || str_starts_with($secretKey, 'rk_'));

        if (!$isConfigured) {
            return response()->json(['data' => []]);
        }

        \Stripe\Stripe::setApiKey($secretKey);

        try {
            if ($user->stripe_id) {
                try {
                    $stripePms = $this->stripeService->listCards($user);
                    $uniquePms = $this->stripeService->deduplicateStripeCards($stripePms->data ?? []);
                    foreach ($uniquePms as $pm) {
                        $this->stripeService->syncPaymentMethod($user, $pm, false);
                    }
                } catch (\Exception $e) {
                    // Continue using locally persisted cards if customer listing fails
                }
            }

            $this->stripeService->deduplicateUserPaymentMethods($user->id);

            $cards = \App\Models\UserPaymentMethod::where('user_id', $user->id)
                ->orderBy('is_default', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            $validCards = [];
            foreach ($cards as $card) {
                if (!empty($card->stripe_payment_method_id)) {
                    try {
                        // Verify if this card ID is valid on the currently configured Stripe Account
                        \Stripe\PaymentMethod::retrieve($card->stripe_payment_method_id);
                        $validCards[] = $card;
                    } catch (\Exception $e) {
                        // Card is invalid or belongs to an old/different Stripe account -> Auto Purge
                        $card->delete();
                    }
                }
            }
                
            return response()->json(['data' => array_values($validCards)]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Delete a saved card.
     */
    public function deleteCard($id)
    {
        $user = $this->resolveAuthenticatedUser();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $ownsLocally = UserPaymentMethod::where('stripe_payment_method_id', $id)
            ->where('user_id', $user->id)
            ->exists();

        if (!$ownsLocally) {
            return response()->json(['error' => 'Not allowed'], 403);
        }

        try {
            // Delete from Stripe (ignore exception if card doesn't exist on current account)
            try {
                $this->stripeService->deleteCard($id);
            } catch (\Exception $e) {
                // Ignore
            }

            // Delete from Local Database
            UserPaymentMethod::where('stripe_payment_method_id', $id)
                ->where('user_id', $user->id)
                ->delete();

            return response()->json(['message' => 'Card deleted successfully']);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Verify and sync a single card from Stripe.
     */
    public function verifyCard($id)
    {
        $user = $this->resolveAuthenticatedUser();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);
        try {
            $card = $this->stripeService->syncPaymentMethod($user, $id, true);
            return response()->json(['data' => $card, 'message' => 'Card verified successfully']);
        } catch (\DomainException $e) {
            return response()->json(['error' => 'Not allowed'], 403);
        } catch (\Exception $e) {
            // If card not found on Stripe, mark as action required
            $localMethod = UserPaymentMethod::where('stripe_payment_method_id', $id)
                ->where('user_id', $user->id)
                ->first();
            
            if ($localMethod) {
                $localMethod->update(['status' => 'action_required']);
            }

            return response()->json(['error' => 'Card could not be verified on Stripe. Action required.'], 400);
        }
    }

    /**
     * Set a payment method as default.
     */
    public function setDefaultCard($id)
    {
        $user = $this->resolveAuthenticatedUser();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);
        if (!UserPaymentMethod::where('user_id', $user->id)->where('stripe_payment_method_id', $id)->exists()) {
            return response()->json(['error' => 'Not allowed'], 403);
        }

        try {
            // 1. Update Stripe
            $this->stripeService->setDefaultPaymentMethod($user, $id);

            // 2. Clear other defaults in DB
            UserPaymentMethod::where('user_id', $user->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            // 3. Set new default in DB
            $updated = UserPaymentMethod::where('user_id', $user->id)
                ->where('stripe_payment_method_id', $id)
                ->update(['is_default' => true]);
            if (!$updated) return response()->json(['error' => 'Not allowed'], 403);

            return response()->json(['message' => 'Default payment method updated successfully']);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Get payment details from a session ID.
     */
    public function getPaymentDetails($sessionId)
    {
        $user = $this->resolveAuthenticatedUser();
        if (!$user) {
            return response()->json(['error' => 'Not allowed'], 403);
        }

        try {
            $session = \Stripe\Checkout\Session::retrieve($sessionId);
            $ownsByCustomer = $user->stripe_id && !empty($session->customer) && $session->customer === $user->stripe_id;
            $emailVerified = method_exists($user, 'hasVerifiedEmail') ? $user->hasVerifiedEmail() : !is_null($user->email_verified_at ?? null);
            $ownsByMetadata = (isset($session->metadata->user_id) && (string) $session->metadata->user_id === (string) $user->id)
                || ($emailVerified && isset($session->metadata->email) && strcasecmp((string) $session->metadata->email, (string) $user->email) === 0);
            if (!$ownsByCustomer && !$ownsByMetadata) {
                return response()->json(['error' => 'Not allowed'], 403);
            }

            $details = $this->stripeService->retrieveSessionPaymentDetails($sessionId);
            return response()->json(['data' => $details]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Calculate Tax via Stripe Tax API or local fallback.
     */
    public function calculateTax(Request $request)
    {
        $validated = $request->validate([
            'amount' => 'nullable|numeric|min:0|max:100000000',
            'address_data' => 'nullable|array',
            'address_data.country' => 'nullable|string|max:80',
            'address_data.state' => 'nullable|string|max:80',
            'address_data.city' => 'nullable|string|max:120',
            'address_data.postalCode' => 'nullable|string|max:20',
            'address_data.zip_code' => 'nullable|string|max:20',
            'address_data.addressLine1' => 'nullable|string|max:255',
            'address_data.street_address' => 'nullable|string|max:255',
            'items' => 'nullable|array|max:100',
            'items.*.product_id' => 'nullable|integer',
            'items.*.price' => 'nullable|numeric|min:0|max:1000000',
            'items.*.quantity' => 'nullable|integer|min:1|max:1000',
        ]);
        $addressData = $validated['address_data'] ?? [];
        $amount = (float) ($validated['amount'] ?? 0);
        $lineItems = $validated['items'] ?? [];

        try {
            $result = $this->stripeService->calculateTax($addressData, $amount, $lineItems);
            // The shopper sees the tax per product, not where we import it from.
            if (!empty($result['tax_items'])) {
                $result['tax_items'] = array_map(
                    fn ($row) => \Illuminate\Support\Arr::except($row, ['source', 'reason']),
                    $result['tax_items']
                );
            }
            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'tax_amount' => 0,
                'error' => $e->getMessage()
            ], 400);
        }
    }
}
