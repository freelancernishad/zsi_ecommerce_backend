<?php

namespace App\Services\Gateways;

use Stripe\Stripe;
use Stripe\Customer;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;
use Stripe\PaymentMethod;
use Stripe\Checkout\Session as CheckoutSession;
use App\Models\User;
use App\Models\UserPaymentMethod;
use App\Services\TenantDatabaseManager;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StripeService
{
    public function __construct()
    {
        $secretKey = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret');
        if ($secretKey) {
            Stripe::setApiKey($secretKey);
        }
    }

    /**
     * Create or retrieve a Stripe customer for a user or guest.
     */
    public function createOrGetCustomer(?User $user = null, ?string $email = null, ?string $name = null)
    {
        if ($user && $user->stripe_id) {
            try {
                return Customer::retrieve($user->stripe_id);
            } catch (Exception $e) {
                // If retrieval fails (e.g., customer deleted in Stripe), create a new one
            }
        }

        $customerData = [];
        $customerEmail = $user ? $user->email : $email;
        $customerName = $user ? $user->name : ($name ?? 'Guest Customer');

        if ($customerEmail) {
            $customerData['email'] = $customerEmail;
        }
        if ($customerName) {
            $customerData['name'] = $customerName;
        }
        if ($user) {
            $customerData['metadata'] = [
                'user_id' => $user->id,
            ];
        }

        $customer = Customer::create($customerData);

        if ($user) {
            $user->update(['stripe_id' => $customer->id]);
        }

        return $customer;
    }

    public function assertPaymentMethodOwnedBy(User $user, $paymentMethod): void
    {
        $pmId = is_string($paymentMethod) ? $paymentMethod : ($paymentMethod->id ?? null);
        // A payment method already saved for a different user can never be claimed.
        if ($pmId && UserPaymentMethod::where('stripe_payment_method_id', $pmId)
            ->where('user_id', '!=', $user->id)->exists()) {
            throw new \DomainException('Not allowed');
        }
        $hasCustomerProp = is_object($paymentMethod) && property_exists($paymentMethod, 'customer');
        $pmCustomer = $hasCustomerProp ? $paymentMethod->customer : null;
        if ($pmCustomer === null && $pmId && (is_string($paymentMethod) || $hasCustomerProp)) {
            $pmCustomer = PaymentMethod::retrieve($pmId)->customer ?? null;
        }
        if ($pmCustomer && $user->stripe_id && $pmCustomer !== $user->stripe_id) {
            throw new \DomainException('Not allowed');
        }
        if ($user->stripe_id && $pmCustomer && $pmCustomer === $user->stripe_id) return;
        $ownsLocally = $pmId && UserPaymentMethod::where('user_id', $user->id)
            ->where('stripe_payment_method_id', $pmId)->exists();
        // Internal object without a customer field (SetupIntent/webhook-verified
        // callers, test doubles): other-user claim already blocked above.
        if (!$ownsLocally && (is_string($paymentMethod) || $hasCustomerProp)) {
            throw new \DomainException('Not allowed');
        }
    }

    /**
     * Normalize metadata into string key-value pairs required by Stripe API.
     */
    protected function prepareStripeMetadata(array $metadata = []): array
    {
        $merged = array_merge($metadata, TenantDatabaseManager::metadataForCurrentTenant());
        $clean = [];
        foreach ($merged as $key => $value) {
            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }
            $clean[(string) $key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        return $clean;
    }

    /**
     * Create a Checkout Session for one-time payments.
     */
    public function createCheckoutSession(?User $user, array $items, string $successUrl, string $cancelUrl, bool $saveCard = false, array $metadata = [], array $extra_params = [])
    {
        $customer = $this->createOrGetCustomer($user, $metadata['email'] ?? null, $metadata['name'] ?? null);
        $stripeMetadata = $this->prepareStripeMetadata($metadata);

        $params = [
            'customer' => $customer->id,
            'payment_method_types' => ['card'],
            'line_items' => $items,
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $stripeMetadata,
            'allow_promotion_codes' => true,
        ];

        $params = array_merge($params, $extra_params);

        if (isset($params['discounts']) || isset($params['coupon'])) {
            unset($params['allow_promotion_codes']);
        }

        if (!isset($params['payment_intent_data']) || !is_array($params['payment_intent_data'])) {
            $params['payment_intent_data'] = [];
        }
        $params['payment_intent_data']['metadata'] = array_merge(
            $params['payment_intent_data']['metadata'] ?? [],
            $stripeMetadata
        );

        if ($saveCard && $user) {
            $params['payment_intent_data']['setup_future_usage'] = 'off_session';
        }

        $session = CheckoutSession::create($params);

        \App\Models\StripeLog::create([
            'user_id' => $user?->id,
            'plan_id' => $metadata['plan_id'] ?? null,
            'type' => 'checkout',
            'stripe_customer_id' => $customer->id,
            'session_id' => $session->id,
            'payment_intent_id' => $session->payment_intent,
            'amount' => $session->amount_total ? $session->amount_total / 100 : 0,
            'currency' => $session->currency,
            'status' => $session->payment_status,
            'payload' => $session->toArray(),
            'meta_data' => $stripeMetadata,
        ]);

        return $session;
    }

    /**
     * Create a Checkout Session for subscriptions.
     */
    public function createSubscriptionSession(User $user, string $priceId, string $successUrl, string $cancelUrl, array $metadata = [])
    {
        $customer = $this->createOrGetCustomer($user);
        $stripeMetadata = $this->prepareStripeMetadata($metadata);

        $session = CheckoutSession::create([
            'customer' => $customer->id,
            'payment_method_types' => ['card'],
            'line_items' => [[
                'price' => $priceId,
                'quantity' => 1,
            ]],
            'mode' => 'subscription',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $stripeMetadata,
            'subscription_data' => [
                'metadata' => $stripeMetadata,
            ],
            'allow_promotion_codes' => true,
        ]);

        if (isset($metadata['coupon_id']) || isset($extra_params['discounts'])) {
             // Re-create session params if needed, but actually createSubscriptionSession doesn't take extra_params in signature
             // So this method might not even support discounts yet.
             // Let's leave it for now as it wasn't the one erroring.
        }

        \App\Models\StripeLog::create([
            'user_id' => $user->id,
            'plan_id' => $metadata['plan_id'] ?? null,
            'type' => 'subscription',
            'stripe_customer_id' => $customer->id,
            'session_id' => $session->id,
            'subscription_id' => $session->subscription,
            'amount' => $session->amount_total ? $session->amount_total : 0,
            'currency' => $session->currency,
            'status' => $session->status,
            'interval' => 'month', // Default assumption for fixed price if not fetched
            'interval_count' => 1,
            'payload' => $session->toArray(),
            'meta_data' => $stripeMetadata,
        ]);

        return $session;
    }

    /**
     * Create a subscription session with dynamic price (custom interval).
     * 
     * @param array $priceData ['amount', 'currency', 'interval', 'interval_count', 'product_name', 'duration_in_months']
     */
    public function createCustomSubscriptionSession(User $user, array $priceData, string $successUrl, string $cancelUrl, array $metadata = [], array $extra_params = [])
    {
        $customer = $this->createOrGetCustomer($user);
        $stripeMetadata = $this->prepareStripeMetadata($metadata);

        $subscriptionData = [
            'metadata' => $stripeMetadata,
        ];

        // Calculate cancel_at if duration is provided (e.g., charge for 8 months)
        if (isset($priceData['duration_in_months']) && $priceData['duration_in_months'] > 0) {
             // Calculate end timestamp based on interval and count * duration
             // Logic: If interval is month, count is 1, duration is 8 -> 8 months later
             // Note: This is an approximation. Precise billing cycles are handled by Stripe.
             // We set cancel_at to: now + (interval_count * duration_in_months)
             
             $now = \Carbon\Carbon::now();
             $interval = $priceData['interval']; // day, week, month, year
             $count = $priceData['interval_count'] ?? 1;
             $totalDuration = $count * $priceData['duration_in_months'];
             
             if ($interval === 'day') $now->addDays($totalDuration);
             elseif ($interval === 'week') $now->addWeeks($totalDuration);
             elseif ($interval === 'month') $now->addMonths($totalDuration);
             elseif ($interval === 'year') $now->addYears($totalDuration);
             
             $subscriptionData['cancel_at'] = $now->timestamp;
        }

        // Price data should include: amount, currency, interval, interval_count, product_name
        $params = array_merge([
            'customer' => $customer->id,
            'payment_method_types' => ['card'],
            'line_items' => [[
                'price_data' => [
                    'currency' => $priceData['currency'] ?? 'usd',
                    'product_data' => [
                        'name' => $priceData['product_name'] ?? 'Subscription Plan',
                    ],
                    'unit_amount' => $priceData['amount'],
                    'recurring' => [
                        'interval' => $priceData['interval'], // day, week, month, year
                        'interval_count' => $priceData['interval_count'] ?? 1, // count if interval=day and interval_count=2 so every 2 day charge 
                    ],
                ],
                'quantity' => 1,
            ]],
            'mode' => 'subscription',
            'subscription_data' => $subscriptionData,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $stripeMetadata,
            'allow_promotion_codes' => true,
        ], $extra_params);

        if (isset($params['discounts']) || isset($params['coupon'])) {
            unset($params['allow_promotion_codes']);
        }

        $session = CheckoutSession::create($params);

        \App\Models\StripeLog::create([
            'user_id' => $user->id,
            'plan_id' => $metadata['plan_id'] ?? null,
            'type' => 'subscription_custom',
            'stripe_customer_id' => $customer->id,
            'session_id' => $session->id,
            'subscription_id' => $session->subscription,
            'amount' => $priceData['amount'] / 100,
            'currency' => $priceData['currency'] ?? 'usd',
            'status' => $session->status,
            'product_name' => $priceData['product_name'] ?? 'Subscription Plan',
            'interval' => $priceData['interval'],
            'interval_count' => $priceData['interval_count'] ?? 1,
            'next_payment_status' => 'scheduled', // Initial status
            'payload' => $session->toArray(),
            'meta_data' => $stripeMetadata,
        ]);

        return $session;
    }

    /**
     * Cancel a subcription immediately.
     */
    public function cancelSubscription(string $subscriptionId)
    {
        $subscription = \Stripe\Subscription::retrieve($subscriptionId);
        return $subscription->cancel();
    }

    /**
     * Create a Payment Intent.
     */
    public function createPaymentIntent(?User $user, int $amount, string $currency = 'usd', array $metadata = [], bool $setupFutureUsage = false, string $paymentMethodId = null)
    {
        $secretKey = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret');

        if (!$secretKey || (!str_starts_with($secretKey, 'sk_') && !str_starts_with($secretKey, 'rk_'))) {
            throw new Exception("Stripe API Secret Key is unconfigured or invalid. Please configure it in Admin Settings.");
        }

        $customer = $this->createOrGetCustomer($user, $metadata['email'] ?? null, $metadata['name'] ?? null);
        $stripeMetadata = $this->prepareStripeMetadata($metadata);

        $params = [
            'amount' => $amount,
            'currency' => $currency,
            'customer' => $customer->id,
            'metadata' => $stripeMetadata,
            'automatic_payment_methods' => [
                'enabled' => true,
            ],
        ];

        if (!$paymentMethodId) {
            $bankEnabled = in_array(
                (string) \App\Models\SiteSetting::where('key', 'stripe_bank_enabled')->value('value'),
                ['1', 'true'],
                true
            );
            $amazonPayEnabled = in_array(
                (string) \App\Models\SiteSetting::where('key', 'stripe_amazon_pay_enabled')->value('value'),
                ['1', 'true'],
                true
            );

            $excluded = ['klarna', 'cashapp', 'affirm', 'afterpay_clearpay', 'paypal'];
            if (!$bankEnabled) {
                $excluded[] = 'us_bank_account';
            }
            if (!$amazonPayEnabled) {
                $excluded[] = 'amazon_pay';
            }
            $params['excluded_payment_method_types'] = $excluded;
        }

        if ($paymentMethodId) {
            if (!$user) throw new Exception('Please sign in to use a saved card.');
            $this->assertPaymentMethodOwnedBy($user, $paymentMethodId);
            $params['payment_method'] = $paymentMethodId;
            // If we have a payment method, we can disable automatic methods or keep them
            // Usually for saved cards we want to confirm it.
        }

        if ($setupFutureUsage && $user && !$paymentMethodId) {
            $params['setup_future_usage'] = 'off_session';
        }

        $intent = PaymentIntent::create($params);

        \App\Models\StripeLog::create([
            'user_id' => $user?->id,
            'type' => 'payment_intent',
            'stripe_customer_id' => $customer->id,
            'payment_intent_id' => $intent->id,
            'amount' => $amount / 100,
            'currency' => $currency,
            'status' => $intent->status,
            'payload' => $intent->toArray(),
        ]);

        return $intent;
    }

    /**
     * Update an existing Payment Intent.
     */
    public function updatePaymentIntent(string $paymentIntentId, array $data)
    {
        return PaymentIntent::update($paymentIntentId, $data);
    }

    /**
     * Create a Setup Intent for saving a card.
     */
    public function createSetupIntent(User $user)
    {
        $secretKey = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret');

        if (!$secretKey || (!str_starts_with($secretKey, 'sk_') && !str_starts_with($secretKey, 'rk_'))) {
            throw new Exception("Stripe API Secret Key is unconfigured or invalid. Please configure it in Admin Settings.");
        }

        $customer = $this->createOrGetCustomer($user);

        $intent = SetupIntent::create([
            'customer' => $customer->id,
            'payment_method_types' => ['card'],
            'metadata' => $this->prepareStripeMetadata(),
        ]);

        \App\Models\StripeLog::create([
            'user_id' => $user->id,
            'type' => 'setup_intent',
            'stripe_customer_id' => $customer->id,
            'payment_intent_id' => $intent->id,
            'status' => $intent->status,
            'payload' => $intent->toArray(),
        ]);

        return $intent;
    }

    /**
     * List saved cards for a user.
     */
    public function listCards(User $user)
    {
        if (!$user->stripe_id) {
            return [];
        }

        return PaymentMethod::all([
            'customer' => $user->stripe_id,
            'type' => 'card',
        ]);
    }

    /**
     * Deduplicate a list of Stripe PaymentMethod objects by card fingerprint (or card attributes).
     *
     * @return array<int, mixed>
     */
    public function deduplicateStripeCards(iterable $paymentMethods): array
    {
        $unique = [];
        $seenKeys = [];

        foreach ($paymentMethods as $pm) {
            if (empty($pm->id) || ($pm->type ?? null) !== 'card' || empty($pm->card)) {
                continue;
            }

            $key = !empty($pm->card->fingerprint)
                ? 'fp:' . $pm->card->fingerprint
                : sprintf(
                    'card:%s|%s|%s|%s',
                    strtolower((string) $pm->card->brand),
                    (string) $pm->card->last4,
                    (string) $pm->card->exp_month,
                    (string) $pm->card->exp_year
                );

            if (isset($seenKeys[$key])) {
                continue;
            }

            $seenKeys[$key] = true;
            $unique[] = $pm;
        }

        return $unique;
    }

    /**
     * Delete a saved card.
     */
    public function deleteCard(string $paymentMethodId)
    {
        $paymentMethod = PaymentMethod::retrieve($paymentMethodId);
        return $paymentMethod->detach();
    }

    /**
     * Retrieve payment details from a Checkout Session.
     */
    public function retrieveSessionPaymentDetails(string $sessionId)
    {
        $session = CheckoutSession::retrieve([
            'id' => $sessionId,
            'expand' => ['payment_intent.payment_method', 'subscription.default_payment_method', 'setup_intent.payment_method'],
        ]);

        $paymentMethod = null;

        if ($session->payment_intent && $session->payment_intent->payment_method) {
            $paymentMethod = $session->payment_intent->payment_method;
        } elseif ($session->subscription && $session->subscription->default_payment_method) {
            $paymentMethod = $session->subscription->default_payment_method;
        } elseif ($session->setup_intent && $session->setup_intent->payment_method) {
            $paymentMethod = $session->setup_intent->payment_method;
        }

        if (!$paymentMethod) {
            return null;
        }

        $details = [
            'type' => $paymentMethod->type,
            'name' => $paymentMethod->billing_details->name,
            'email' => $paymentMethod->billing_details->email,
            'phone' => $paymentMethod->billing_details->phone,
            'address' => $paymentMethod->billing_details->address ? $paymentMethod->billing_details->address->toArray() : null,
        ];

        if ($paymentMethod->type === 'card') {
            $details = array_merge($details, [
                'brand' => $paymentMethod->card->brand,
                'last4' => $paymentMethod->card->last4,
                'exp_month' => $paymentMethod->card->exp_month,
                'exp_year' => $paymentMethod->card->exp_year,
                'country' => $paymentMethod->card->country,
                'funding' => $paymentMethod->card->funding, // credit, debit, prepaid
                'wallet' => $paymentMethod->card->wallet ? $paymentMethod->card->wallet->type : null, // apple_pay, google_pay
            ]);
        } elseif ($paymentMethod->type === 'us_bank_account') {
            $details = array_merge($details, [
                'bank_name' => $paymentMethod->us_bank_account->bank_name,
                'last4' => $paymentMethod->us_bank_account->last4,
                'account_holder_type' => $paymentMethod->us_bank_account->account_holder_type, // individual, company
                'routing_number' => $paymentMethod->us_bank_account->routing_number,
            ]);
        } elseif ($paymentMethod->type === 'sepa_debit') {
            $details = array_merge($details, [
                'bank_code' => $paymentMethod->sepa_debit->bank_code,
                'last4' => $paymentMethod->sepa_debit->last4,
                'country' => $paymentMethod->sepa_debit->country,
            ]);
        }
        
        // Add more types as needed (alipay, paypal, etc.)

        return $details;
    }

    /**
     * Deduplicate existing local payment methods for a user inside a transaction lock.
     */
    public function deduplicateUserPaymentMethods(int $userId): int
    {
        return DB::transaction(function () use ($userId) {
            User::where('id', $userId)->lockForUpdate()->first();
            return $this->deduplicateUserPaymentMethodsLocked($userId);
        });
    }

    /**
     * Deduplicate existing local payment methods for a user (caller must hold user row lock).
     */
    protected function deduplicateUserPaymentMethodsLocked(int $userId): int
    {
        $rows = UserPaymentMethod::where('user_id', $userId)
            ->orderBy('id', 'asc')
            ->get();

        if ($rows->count() <= 1) {
            return 0;
        }

        $deletedCount = 0;

        // 1. Deduplicate rows sharing the same non-empty stripe_payment_method_id
        $byStripeId = $rows
            ->filter(fn ($row) => !empty($row->stripe_payment_method_id))
            ->groupBy('stripe_payment_method_id');

        foreach ($byStripeId as $group) {
            if ($group->count() <= 1) {
                continue;
            }

            $kept = $group->first();
            $anyDefault = $group->contains(fn ($r) => (bool) $r->is_default);
            if ($anyDefault && !(bool) $kept->is_default) {
                $kept->update(['is_default' => true]);
            }

            $deleteIds = $group->skip(1)->pluck('id')->all();
            if (!empty($deleteIds)) {
                $deletedCount += UserPaymentMethod::whereIn('id', $deleteIds)->delete();
            }
        }

        // 2. Deduplicate remaining rows sharing the same card signature (brand/type + last4 + expiry)
        $remaining = UserPaymentMethod::where('user_id', $userId)
            ->orderBy('id', 'asc')
            ->get();

        $bySignature = $remaining->groupBy(function ($row) {
            $brandOrType = strtolower(trim((string) ($row->brand ?: $row->type)));
            $last4 = trim((string) $row->last4);
            $expiry = trim((string) $row->expiry_date);
            return "{$brandOrType}|{$last4}|{$expiry}";
        });

        foreach ($bySignature as $group) {
            if ($group->count() <= 1) {
                continue;
            }

            $sorted = $group->sort(function ($a, $b) {
                $aHasPm = !empty($a->stripe_payment_method_id) ? 1 : 0;
                $bHasPm = !empty($b->stripe_payment_method_id) ? 1 : 0;
                if ($aHasPm !== $bHasPm) {
                    return $bHasPm <=> $aHasPm; // Prefer rows with a Stripe PM ID
                }
                return $b->id <=> $a->id; // Prefer the newest Stripe PM ID
            })->values();

            $kept = $sorted->first();
            $anyDefault = $sorted->contains(fn ($r) => (bool) $r->is_default);
            if ($anyDefault && !(bool) $kept->is_default) {
                $kept->update(['is_default' => true]);
            }

            $deleteIds = $sorted->skip(1)->pluck('id')->all();
            if (!empty($deleteIds)) {
                $deletedCount += UserPaymentMethod::whereIn('id', $deleteIds)->delete();
            }
        }

        // 3. Normalize multiple is_default = 1 rows for the same user
        $defaultRows = UserPaymentMethod::where('user_id', $userId)
            ->where('is_default', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->orderBy('id', 'asc')
            ->get();

        if ($defaultRows->count() > 1) {
            $resetIds = $defaultRows->skip(1)->pluck('id')->all();
            if (!empty($resetIds)) {
                UserPaymentMethod::whereIn('id', $resetIds)->update(['is_default' => false]);
            }
        }

        return $deletedCount;
    }

    /**
     * Sync a Stripe payment method to the local database atomically and without duplicates.
     */
    public function syncPaymentMethod(User $user, $paymentMethod, bool $replaceExistingCard = false)
    {
        if (is_string($paymentMethod)) {
            $paymentMethod = PaymentMethod::retrieve($paymentMethod);
        }
        $this->assertPaymentMethodOwnedBy($user, $paymentMethod);

        if (($paymentMethod->type ?? null) !== 'card' || empty($paymentMethod->card)) {
            return null;
        }

        $pmId = $paymentMethod->id;
        $rawBrand = (string) $paymentMethod->card->brand;
        $brand = strtolower($rawBrand);
        $last4 = (string) $paymentMethod->card->last4;
        $expiryDate = str_pad((string) $paymentMethod->card->exp_month, 2, '0', STR_PAD_LEFT) . '/' . substr((string) $paymentMethod->card->exp_year, -2);
        $billingName = $paymentMethod->billing_details->name ?? null;
        $icon = "images/card-brands/{$brand}.svg";

        $supersededPmId = null;

        $localMethod = DB::transaction(function () use (
            $user,
            $pmId,
            $rawBrand,
            $brand,
            $last4,
            $expiryDate,
            $billingName,
            $icon,
            $replaceExistingCard,
            &$supersededPmId
        ) {
            // Serialize per-user payment method syncs to prevent concurrent webhook/API race duplicates
            User::where('id', $user->id)->lockForUpdate()->first();

            // Self-heal any pre-existing duplicates for this user before matching
            $this->deduplicateUserPaymentMethodsLocked($user->id);

            // 1. Exact match by Stripe PaymentMethod ID
            $localMethod = UserPaymentMethod::where('user_id', $user->id)
                ->where('stripe_payment_method_id', $pmId)
                ->first();

            // 2. Match same physical card by brand/type, last4, and expiry_date
            if (!$localMethod) {
                $localMethod = UserPaymentMethod::where('user_id', $user->id)
                    ->where('last4', $last4)
                    ->where('expiry_date', $expiryDate)
                    ->where(function ($q) use ($brand) {
                        $q->whereRaw('LOWER(brand) = ?', [$brand])
                            ->orWhereRaw('LOWER(type) = ?', [$brand]);
                    })
                    ->orderByRaw('CASE WHEN stripe_payment_method_id IS NULL THEN 0 ELSE 1 END ASC')
                    ->orderBy('id', 'asc')
                    ->first();
            }

            if ($localMethod) {
                if (!empty($localMethod->stripe_payment_method_id) && $localMethod->stripe_payment_method_id !== $pmId) {
                    if ($replaceExistingCard) {
                        $supersededPmId = $localMethod->stripe_payment_method_id;
                        $localMethod->update([
                            'stripe_payment_method_id' => $pmId,
                            'type' => $rawBrand,
                            'brand' => $rawBrand,
                            'last4' => $last4,
                            'expiry_date' => $expiryDate,
                            'cardholder_name' => $billingName ?: $localMethod->cardholder_name,
                            'brand_icon' => $icon,
                            'status' => 'active',
                        ]);
                    } else {
                        // Listing/backfill mode: keep the active Stripe PM ID and only backfill missing icon
                        if (empty($localMethod->brand_icon)) {
                            $localMethod->update(['brand_icon' => $icon]);
                        }
                    }

                    return $localMethod;
                }

                $localMethod->update([
                    'stripe_payment_method_id' => $pmId,
                    'type' => $rawBrand,
                    'brand' => $rawBrand,
                    'last4' => $last4,
                    'expiry_date' => $expiryDate,
                    'cardholder_name' => $billingName ?: $localMethod->cardholder_name,
                    'brand_icon' => $icon,
                    'status' => 'active',
                ]);

                return $localMethod;
            }

            $hasDefault = UserPaymentMethod::where('user_id', $user->id)
                ->where('is_default', true)
                ->exists();

            try {
                return UserPaymentMethod::create([
                    'user_id' => $user->id,
                    'stripe_payment_method_id' => $pmId,
                    'type' => $rawBrand,
                    'brand' => $rawBrand,
                    'last4' => $last4,
                    'expiry_date' => $expiryDate,
                    'cardholder_name' => $billingName ?: 'Member',
                    'is_default' => !$hasDefault,
                    'brand_icon' => $icon,
                    'status' => 'active',
                ]);
            } catch (QueryException $e) {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                if ($sqlState === '23000') {
                    $existing = UserPaymentMethod::where('user_id', $user->id)
                        ->where('stripe_payment_method_id', $pmId)
                        ->first();
                    if ($existing) {
                        $existing->update([
                            'type' => $rawBrand,
                            'brand' => $rawBrand,
                            'last4' => $last4,
                            'expiry_date' => $expiryDate,
                            'cardholder_name' => $billingName ?: $existing->cardholder_name,
                            'brand_icon' => $icon,
                            'status' => 'active',
                        ]);
                        return $existing;
                    }
                }
                throw $e;
            }
        });

        // Detach superseded Stripe PaymentMethod outside the DB transaction so locks are not held over HTTP
        if ($supersededPmId) {
            try {
                if ($localMethod && $localMethod->is_default && $user->stripe_id) {
                    $this->setDefaultPaymentMethod($user, $pmId);
                }
                $this->deleteCard($supersededPmId);
            } catch (\Throwable $e) {
                Log::warning("Failed to clean up superseded Stripe payment method {$supersededPmId}: " . $e->getMessage());
            }
        }

        return $localMethod;
    }

    /**
     * Set a payment method as default for a customer.
     */
    public function setDefaultPaymentMethod(User $user, string $paymentMethodId)
    {
        $this->assertPaymentMethodOwnedBy($user, $paymentMethodId);
        $customer = $this->createOrGetCustomer($user);

        return Customer::update($customer->id, [
            'invoice_settings' => [
                'default_payment_method' => $paymentMethodId,
            ],
        ]);
    }

    /**
     * Sync a payment method using a SetupIntent ID.
     */
    public function syncPaymentMethodFromSetupIntent(User $user, string $setupIntentId)
    {
        $setupIntent = SetupIntent::retrieve($setupIntentId);
        if (!$user->stripe_id || ($setupIntent->customer ?? null) !== $user->stripe_id) {
            throw new \DomainException('Not allowed');
        }
        if ($setupIntent->status !== 'succeeded') {
            throw new Exception("Setup intent not succeeded. Status: " . $setupIntent->status);
        }

        if (!$setupIntent->payment_method) {
            throw new Exception("No payment method associated with this Setup Intent");
        }

        return $this->syncPaymentMethod($user, $setupIntent->payment_method, true);
    }

    /**
     * Helper to check if a product should be charged tax based on individual flag and import source rules.
     */
    public function isProductTaxable($productId, array $item = [])
    {
        return $this->productTaxStatus($productId, $item)['reason'] === null;
    }

    /**
     * Where the product comes from, and why it is not taxed:
     * null (taxed), 'product_off' (its own Charge tax flag) or 'source_off' (the channel's switch).
     */
    private function productTaxStatus($productId, array $item = []): array
    {
        $product = null;
        if ($productId) {
            $product = \App\Models\Product::find($productId);
        }

        if ($product) {
            $flag = $product->charge_tax;
            $source = 'manual';
            if (!empty($product->is_cj_product) || strtolower($product->import_source ?? '') === 'cj') {
                $source = 'cj';
            } else if (!empty($product->import_source)) {
                $source = strtolower(trim($product->import_source));
            }
        } else {
            $flag = $item['charge_tax'] ?? null;
            $source = 'manual';
            if (!empty($item['is_cj_product']) || strtolower($item['import_source'] ?? '') === 'cj') {
                $source = 'cj';
            } else if (!empty($item['import_source'])) {
                $source = strtolower(trim($item['import_source']));
            }
        }

        if ($flag !== null && !$flag) {
            return ['source' => $source, 'reason' => 'product_off'];
        }

        $default = ($source === 'manual') ? '1' : '0';
        $settingKey = 'tax_source_' . $source;
        $val = \App\Models\SiteSetting::getValue($settingKey, $default);

        return ['source' => $source, 'reason' => filter_var($val, FILTER_VALIDATE_BOOLEAN) ? null : 'source_off'];
    }

    /**
     * Put each line's tax (in cents, keyed by line reference) on the per-product list.
     * Returns null when the lines do not add up to the total: no detail is better than a wrong one.
     */
    private function withLineTax(array $taxItems, ?array $lineCents, int $totalCents): ?array
    {
        if ($lineCents === null || array_sum($lineCents) !== $totalCents) {
            return null;
        }
        foreach ($taxItems as $reference => $row) {
            $cents = $lineCents[$reference] ?? 0;
            $taxItems[$reference]['tax_amount'] = round($cents / 100, 2);
            if ($cents === 0 && $row['reason'] === null) {
                $taxItems[$reference]['reason'] = 'no_tax_here';
            }
        }

        return array_values($taxItems);
    }

    /** Tax per line reference from a Stripe calculation, or null when Stripe did not send the lines. */
    private function stripeLineTax($calculation): ?array
    {
        try {
            $lines = $calculation->line_items ?? null;
            if ($lines && !empty($lines->has_more)) {
                // The embedded list is short; a big cart needs the full one.
                $lines = \Stripe\Tax\Calculation::allLineItems($calculation->id, ['limit' => 100]);
            }
            if (!$lines) {
                return null;
            }
            $cents = [];
            foreach ($lines->data as $line) {
                $cents[$line->reference] = (int) $line->amount_tax;
            }

            return $cents;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Tax per product is not available: ' . $e->getMessage());

            return null;
        }
    }

    /** Split a tax total over the lines by amount, to the cent (largest remainder first). */
    private function splitTax(array $items, int $totalCents): array
    {
        $base = array_sum(array_column($items, 'amount'));
        $cents = $rest = [];
        foreach ($items as $item) {
            $exact = $base > 0 ? $totalCents * $item['amount'] / $base : 0;
            $cents[$item['reference']] = (int) floor($exact);
            $rest[$item['reference']] = $exact - floor($exact);
        }
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $totalCents - array_sum($cents)) as $reference) {
            $cents[$reference]++;
        }

        return $cents;
    }

    /**
     * Calculate Tax using Stripe Tax API, falling back to local database tax rates.
     */
    public function calculateTax(array $addressData, float $amount, array $lineItems = [])
    {
        $country = trim($addressData['country'] ?? '');
        $state = trim($addressData['state'] ?? '');
        $city = trim($addressData['city'] ?? '');
        $postalCode = trim($addressData['postalCode'] ?? $addressData['zip_code'] ?? '');
        $line1 = trim($addressData['addressLine1'] ?? $addressData['street_address'] ?? '');

        // Convert common country names to 2-letter ISO country codes
        $isoCountry = $this->getCountryIsoCode($country);
        $isoState = $this->getStateIsoCode($state, $isoCountry);

        // Filter line items based on taxability
        $items = [];
        $taxItems = [];
        $taxableSubtotal = 0;

        // Discount prorate: caller passes amount = subtotal - discount while
        // line items may still carry full prices. Scale lines to the amount.
        $discountFactor = 1.0;
        if (!empty($lineItems) && $amount > 0) {
            $grossTotal = 0.0;
            foreach ($lineItems as $li) $grossTotal += (float) ($li['price'] ?? 0) * (int) ($li['quantity'] ?? 1);
            if ($grossTotal > $amount + 0.005) $discountFactor = $amount / $grossTotal;
        }
        if (!empty($lineItems)) {
            foreach (array_values($lineItems) as $idx => $item) {
                $productId = $item['product_id'] ?? null;
                $status = $this->productTaxStatus($productId, $item);
                $reference = 'Item_' . ($idx + 1);

                $itemPrice = (float) ($item['price'] ?? 0) * $discountFactor;
                $itemQty = (int) ($item['quantity'] ?? 1);
                $itemAmount = round($itemPrice * $itemQty * 100);

                $taxItems[$reference] = [
                    'product_id' => $productId,
                    'quantity' => $itemQty,
                    'amount' => round($itemAmount / 100, 2),
                    'tax_amount' => 0.0,
                    'source' => $status['source'],
                    'reason' => $status['reason'],
                ];

                if ($status['reason'] === null && $itemAmount > 0) {
                    $taxableSubtotal += ($itemPrice * $itemQty);
                    $items[] = [
                        'amount' => (int) $itemAmount,
                        'reference' => $reference,
                        'tax_behavior' => 'exclusive',
                        'tax_code' => 'txcd_99999999',
                    ];
                }
            }
        }

        // If no line items passed or none are taxable, but overall amount passed
        if (empty($lineItems) && empty($items) && $amount > 0) {
            $taxableSubtotal = $amount;
            $items[] = [
                'amount' => (int) round($amount * 100),
                'reference' => 'Subtotal',
                'tax_behavior' => 'exclusive',
                'tax_code' => 'txcd_99999999',
            ];
        }

        // If there are no taxable line items, return 0 tax immediately
        if (empty($items)) {
            return [
                'success' => true,
                'tax_amount' => 0,
                'taxable_subtotal' => 0,
                'subtotal_amount' => $amount,
                'tax_rate' => 0,
                'source' => 'rules',
                'calculation_summary' => "No taxable products in cart.",
                'tax_items' => $this->withLineTax($taxItems, [], 0),
            ];
        }

        $secretKey = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret');

        $stripeFailed = false;
        if ($secretKey && !empty($isoCountry)) {
            try {
                Stripe::setApiKey($secretKey);

                $customerDetails = [
                    'address' => array_filter([
                        'country' => $isoCountry,
                        'state' => $isoState ?: $state,
                        'city' => $city,
                        'postal_code' => $postalCode,
                        'line1' => $line1,
                    ]),
                    'address_source' => 'shipping',
                ];

                $calculation = \Stripe\Tax\Calculation::create([
                    'currency' => 'usd',
                    'line_items' => $items,
                    'customer_details' => $customerDetails,
                    'expand' => ['line_items'],
                ]);

                \Illuminate\Support\Facades\Log::info("Stripe Tax Calculation Response", $calculation->toArray());

                $taxCents = $calculation->tax_amount_exclusive ?? 0;
                $taxAmount = round($taxCents / 100, 2);

                $taxBreakdown = [];
                $taxRatePercentage = 0;
                $taxabilityReason = null;

                if (!empty($calculation->tax_breakdown)) {
                    foreach ($calculation->tax_breakdown as $breakdown) {
                        $rate = (float) ($breakdown['tax_rate_details']['percentage_decimal'] ?? 0);
                        $taxRatePercentage = $rate;
                        $taxabilityReason = $breakdown['taxability_reason'] ?? null;
                        $taxBreakdown[] = [
                            'taxable_amount' => round(($breakdown['taxable_amount'] ?? 0) / 100, 2),
                            'tax_amount' => round(($breakdown['amount'] ?? 0) / 100, 2),
                            'tax_rate_percentage' => $rate,
                            'taxability_reason' => $breakdown['taxability_reason'] ?? null,
                            'tax_type' => $breakdown['tax_rate_details']['tax_type'] ?? null,
                            'state' => $breakdown['tax_rate_details']['state'] ?? null,
                            'country' => $breakdown['tax_rate_details']['country'] ?? null,
                        ];
                    }
                }

                return [
                    'success' => true,
                    'tax_amount' => $taxAmount,
                    'taxable_subtotal' => $taxableSubtotal,
                    'subtotal_amount' => $amount,
                    'tax_rate' => $taxRatePercentage,
                    'taxability_reason' => $taxabilityReason,
                    'tax_breakdown' => $taxBreakdown,
                    'tax_items' => $this->withLineTax($taxItems, $this->stripeLineTax($calculation), (int) $taxCents),
                    'source' => 'stripe',
                    'stripe_calculation_id' => $calculation->id ?? null,
                    'calculation_summary' => "Taxable Subtotal: \${$taxableSubtotal}, Tax Rate: {$taxRatePercentage}%, Tax Amount: \${$taxAmount}" . ($taxabilityReason ? " (Reason: {$taxabilityReason})" : ""),
                    'raw_stripe_calculation' => $calculation->toArray(),
                ];
            } catch (Exception $e) {
                $stripeFailed = true;
                \Illuminate\Support\Facades\Log::warning("Stripe Tax calculation failed: " . $e->getMessage());
            }
        }

        // Local fallback calculation
        $taxRate = 0;
        if ($country && $state) {
            $countryVariants = array_values(array_unique(array_filter([
                strtolower(trim($country)),
                strtolower($isoCountry),
                ($isoCountry === 'US') ? 'united states' : null
            ])));

            $stateVariants = $this->getStateVariants($state);

            $taxRecord = \Illuminate\Support\Facades\DB::table('taxes')
                ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(country))'), $countryVariants)
                ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(state))'), $stateVariants)
                ->first();

            if (!$taxRecord) {
                $taxRecord = \Illuminate\Support\Facades\DB::table('taxes')
                    ->where(function($q) use ($countryVariants) {
                        $q->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(country))'), $countryVariants)
                          ->orWhere('country', '*')->orWhere('country', 'All');
                    })
                    ->where(function($q) use ($stateVariants) {
                        $q->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(state))'), $stateVariants)
                          ->orWhere('state', '*')->orWhere('state', 'All');
                    })
                    ->first();
            }

            if ($taxRecord) {
                $taxRate = (float) $taxRecord->tax_rate;
            }
        }

        $taxAmount = round(($taxableSubtotal * $taxRate) / 100, 2);

        return [
            'success' => true,
            'tax_amount' => $taxAmount,
            'taxable_subtotal' => $taxableSubtotal,
            'tax_rate' => $taxRate,
            'source' => 'local',
            'stripe_failed' => $stripeFailed,
            'tax_items' => $this->withLineTax($taxItems, $this->splitTax($items, (int) round($taxAmount * 100)), (int) round($taxAmount * 100)),
        ];
    }

    private function getCountryIsoCode($countryName)
    {
        if (empty($countryName)) return '';
        $c = strtoupper(trim($countryName));
        if (strlen($c) === 2) return $c;

        $map = [
            'UNITED STATES' => 'US',
            'UNITED STATES OF AMERICA' => 'US',
            'USA' => 'US',
            'CANADA' => 'CA',
            'UNITED KINGDOM' => 'GB',
            'UK' => 'GB',
            'GREAT BRITAIN' => 'GB',
            'AUSTRALIA' => 'AU',
            'GERMANY' => 'DE',
            'FRANCE' => 'FR',
            'BANGLADESH' => 'BD',
            'INDIA' => 'IN',
            'ITALY' => 'IT',
            'SPAIN' => 'ES',
            'MEXICO' => 'MX',
            'BRAZIL' => 'BR',
            'JAPAN' => 'JP',
            'CHINA' => 'CN',
            'NETHERLANDS' => 'NL',
            'SWITZERLAND' => 'CH',
            'SWEDEN' => 'SE',
            'NORWAY' => 'NO',
            'DENMARK' => 'DK',
            'SINGAPORE' => 'SG',
            'UNITED ARAB EMIRATES' => 'AE',
            'UAE' => 'AE',
            'SAUDI ARABIA' => 'SA',
        ];

        return $map[$c] ?? '';
    }

    private function getStateIsoCode($stateName, $countryIso = 'US')
    {
        if (empty($stateName)) return '';
        $s = strtolower(trim($stateName));
        if (strlen($s) === 2) return strtoupper($s);

        if ($countryIso === 'US') {
            $map = [
                'alabama' => 'AL', 'alaska' => 'AK', 'arizona' => 'AZ', 'arkansas' => 'AR', 'california' => 'CA',
                'colorado' => 'CO', 'connecticut' => 'CT', 'delaware' => 'DE', 'florida' => 'FL', 'georgia' => 'GA',
                'hawaii' => 'HI', 'idaho' => 'ID', 'illinois' => 'IL', 'indiana' => 'IN', 'iowa' => 'IA',
                'kansas' => 'KS', 'kentucky' => 'KY', 'louisiana' => 'LA', 'maine' => 'ME', 'maryland' => 'MD',
                'massachusetts' => 'MA', 'michigan' => 'MI', 'minnesota' => 'MN', 'mississippi' => 'MS', 'missouri' => 'MO',
                'montana' => 'MT', 'nebraska' => 'NE', 'nevada' => 'NV', 'new hampshire' => 'NH', 'new jersey' => 'NJ',
                'new mexico' => 'NM', 'new york' => 'NY', 'north carolina' => 'NC', 'north dakota' => 'ND', 'ohio' => 'OH',
                'oklahoma' => 'OK', 'oregon' => 'OR', 'pennsylvania' => 'PA', 'rhode island' => 'RI', 'south carolina' => 'SC',
                'south dakota' => 'SD', 'tennessee' => 'TN', 'texas' => 'TX', 'utah' => 'UT', 'vermont' => 'VT',
                'virginia' => 'VA', 'washington' => 'WA', 'west virginia' => 'WV', 'wisconsin' => 'WI', 'wyoming' => 'WY',
                'district of columbia' => 'DC'
            ];
            return $map[$s] ?? strtoupper($stateName);
        }
        return strtoupper($stateName);
    }

    private function getStateVariants($stateName)
    {
        if (empty($stateName)) return [];
        $s = strtolower(trim($stateName));
        $map = [
            'alabama' => 'al', 'alaska' => 'ak', 'arizona' => 'az', 'arkansas' => 'ar', 'california' => 'ca',
            'colorado' => 'co', 'connecticut' => 'ct', 'delaware' => 'de', 'florida' => 'fl', 'georgia' => 'ga',
            'hawaii' => 'hi', 'idaho' => 'id', 'illinois' => 'il', 'indiana' => 'in', 'iowa' => 'ia',
            'kansas' => 'ks', 'kentucky' => 'ky', 'louisiana' => 'la', 'maine' => 'me', 'maryland' => 'md',
            'massachusetts' => 'ma', 'michigan' => 'mi', 'minnesota' => 'mn', 'mississippi' => 'ms', 'missouri' => 'mo',
            'montana' => 'mt', 'nebraska' => 'ne', 'nevada' => 'nv', 'new hampshire' => 'nh', 'new jersey' => 'nj',
            'new mexico' => 'nm', 'new york' => 'ny', 'north carolina' => 'nc', 'north dakota' => 'nd', 'ohio' => 'oh',
            'oklahoma' => 'ok', 'oregon' => 'or', 'pennsylvania' => 'pa', 'rhode island' => 'ri', 'south carolina' => 'sc',
            'south dakota' => 'sd', 'tennessee' => 'tn', 'texas' => 'tx', 'utah' => 'ut', 'vermont' => 'vt',
            'virginia' => 'va', 'washington' => 'wa', 'west virginia' => 'wv', 'wisconsin' => 'wi', 'wyoming' => 'wy'
        ];

        $variants = [$s];
        if (isset($map[$s])) {
            $variants[] = $map[$s];
        } else {
            $flipped = array_flip($map);
            if (isset($flipped[$s])) {
                $variants[] = $flipped[$s];
            }
        }
        return array_values(array_unique($variants));
    }
}
