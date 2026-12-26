<?php

namespace App\Services\Gateways;

use App\Exceptions\OrderPaymentStartedException;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderPaymentClaim;
use App\Services\TenantDatabaseManager;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;

/**
 * Stripe payments of shop orders: an order has at most one open payment, and only
 * a payment that was made for the order can settle it.
 */
class StripeOrderPayment
{
    public function __construct(private StripeService $stripe, private StripeWebhookService $webhooks)
    {
    }

    /**
     * The open payment of the order when nothing changed, otherwise a new one.
     *
     * @throws OrderPaymentStartedException when the order must not be charged again
     */
    public function intent(Order $order, ?User $user, int $amount, array $metadata, bool $saveCard, ?string $paymentMethodId): PaymentIntent
    {
        $fingerprint = hash('sha256', json_encode(['intent', $amount, $user?->id, $saveCard, $paymentMethodId]));

        return $this->exclusive($order, function () use ($order, $user, $amount, $metadata, $saveCard, $paymentMethodId, $fingerprint) {
            $open = $this->takeOpenPayment($order, $fingerprint);
            if ($open instanceof PaymentIntent) {
                return $open;
            }
            $intent = $this->stripe->createPaymentIntent($user, $amount, 'usd', $metadata, $saveCard, $paymentMethodId);
            $this->rememberOpenPayment($order, $intent->id, $fingerprint);

            return $intent;
        });
    }

    /** A new Stripe checkout page; the older open page or payment of the order is closed first. */
    public function checkoutSession(Order $order, ?User $user, array $items, string $successUrl, string $cancelUrl, bool $saveCard, array $metadata): CheckoutSession
    {
        return $this->exclusive($order, function () use ($order, $user, $items, $successUrl, $cancelUrl, $saveCard, $metadata) {
            $this->takeOpenPayment($order, null);
            // The coupon is already inside the order total; a Stripe promotion
            // code must not reduce the paid amount below the order total.
            $session = $this->stripe->createCheckoutSession($user, $items, $successUrl, $cancelUrl, $saveCard, $metadata,
                ['allow_promotion_codes' => false]);
            $this->rememberOpenPayment($order, $session->id, null);

            return $session;
        });
    }

    /** Read a payment from Stripe together with its charge, so that a refund can be seen. */
    public function retrieve(string $paymentIntentId): PaymentIntent
    {
        return PaymentIntent::retrieve(['id' => $paymentIntentId, 'expand' => ['latest_charge']]);
    }

    /** Save what this payment means for the order. Returns null when it counts, otherwise the reason. */
    public function settle(Order $order, PaymentIntent $intent, string $source): ?string
    {
        if ($problem = OrderPaymentClaim::stripeProblem($intent, $order)) {
            return $problem;
        }
        if ($intent->status === 'succeeded') {
            $this->webhooks->markOrderPaidFromStripe(
                ['order_id' => (string) $order->id, 'order_number' => $order->order_number],
                $intent->id,
                $source,
                ['stripe_payment_intent_id' => $intent->id],
                (int) ($intent->amount_received ?? $intent->amount ?? 0),
                $intent->currency ?? null
            );

            return in_array($order->refresh()->payment_status, ['paid', 'partially_refunded'], true)
                ? null
                : 'This payment could not be booked on the order. Please contact us.';
        }
        if ($intent->status === 'processing') {
            return DB::transaction(function () use ($order, $intent) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->first();
                if (OrderPaymentClaim::usedByOther($locked, [$intent->id])) {
                    return 'Payment does not belong to this order';
                }
                if (in_array($locked->payment_status, ['pending', 'unpaid', 'failed'], true)) {
                    $locked->update(['payment_status' => 'processing', 'transaction_id' => $intent->id]);
                }

                return null;
            });
        }

        return 'Payment not completed (status: ' . $intent->status . ')';
    }

    private function exclusive(Order $order, Closure $work): mixed
    {
        return Cache::lock('order-payment-' . TenantDatabaseManager::currentDatabase() . '-' . $order->id, 60)->block(15, $work);
    }

    /**
     * Look at the payment that was opened before. Returns it when it can be used again,
     * closes it otherwise, and stops when the customer has paid already.
     */
    private function takeOpenPayment(Order $order, ?string $fingerprint): ?PaymentIntent
    {
        $order->refresh();
        $open = $order->payment_details['open_stripe_payment'] ?? null;
        $id = is_array($open) ? (string) ($open['id'] ?? '') : '';
        if ($id === '') {
            return null;
        }

        try {
            if (str_starts_with($id, 'cs_')) {
                $session = CheckoutSession::retrieve($id);
                if ($session->status === 'complete') {
                    throw new OrderPaymentStartedException(
                        $session->payment_status === 'paid' ? OrderPaymentStartedException::PAID : OrderPaymentStartedException::PROCESSING,
                        is_string($session->payment_intent) ? $session->payment_intent : null
                    );
                }
                if ($session->status === 'open') {
                    $session->expire();
                }

                return null;
            }

            $intent = PaymentIntent::retrieve($id);
        } catch (InvalidRequestException $e) {
            if ($e->getStripeCode() === 'resource_missing') {
                return null; // The shop uses another Stripe account now.
            }
            throw new OrderPaymentStartedException(OrderPaymentStartedException::PROCESSING);
        }

        if ($intent->status === 'succeeded') {
            throw new OrderPaymentStartedException(OrderPaymentStartedException::PAID, $intent->id);
        }
        if ($intent->status === 'processing') {
            throw new OrderPaymentStartedException(OrderPaymentStartedException::PROCESSING, $intent->id);
        }
        if ($intent->status === 'canceled') {
            return null;
        }
        if ($fingerprint !== null && hash_equals((string) ($open['fingerprint'] ?? ''), $fingerprint)) {
            return $intent;
        }

        try {
            $intent->cancel();
        } catch (InvalidRequestException) {
            // It was paid between the two calls.
            throw new OrderPaymentStartedException(OrderPaymentStartedException::PROCESSING, $intent->id);
        }

        return null;
    }

    private function rememberOpenPayment(Order $order, string $id, ?string $fingerprint): void
    {
        DB::transaction(function () use ($order, $id, $fingerprint) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            $details = is_array($locked->payment_details) ? $locked->payment_details : [];
            $details['open_stripe_payment'] = ['id' => $id, 'fingerprint' => $fingerprint];
            $locked->update(['payment_details' => $details]);
        });
        $order->refresh();
    }
}
