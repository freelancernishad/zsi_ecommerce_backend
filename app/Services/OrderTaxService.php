<?php

namespace App\Services;

use App\Models\Order;
use App\Services\Gateways\StripeService;
use Illuminate\Support\Str;

/** Sales tax for orders an admin creates or edits, by the same rules as the checkout. */
class OrderTaxService
{
    private const UNAVAILABLE = 'The exact tax could not be calculated, so nothing was saved. Check the shipping address and try again.';

    public function __construct(private StripeService $stripe)
    {
    }

    /**
     * Throws a DomainException when Stripe is set up but gives no answer: tax is never guessed.
     *
     * @param array $lines each: product_id, price, quantity (optional: variant_id, name)
     * @return array{tax: float, rate: float, details: ?array, source: string}
     */
    public function quote(array $address, array $lines, float $discount = 0): array
    {
        $lines = array_values($lines);
        $base = $this->taxableBase($lines, $discount);
        if ($base <= 0) {
            return ['tax' => 0.0, 'rate' => 0.0, 'details' => null, 'source' => 'rules'];
        }

        // calculateTax spreads the discount over the lines itself.
        $result = $this->stripe->calculateTax($address, $base, $lines);
        if (!empty($result['stripe_failed'])) {
            throw new \DomainException(self::UNAVAILABLE);
        }

        return [
            'tax' => max(0.0, round((float) ($result['tax_amount'] ?? 0), 2)),
            'rate' => max(0.0, (float) ($result['tax_rate'] ?? 0)),
            'details' => self::details($result, $lines),
            'source' => (string) ($result['source'] ?? 'local'),
        ];
    }

    /**
     * Tax of an order after an edit. Call it before the items are changed.
     *
     * Nothing taxable changed: the tax the customer was charged stays. A charged tax is never
     * replaced by zero only because it cannot be calculated (e.g. a POS order without an address).
     */
    public function requote(Order $order, array $lines, float $discount): array
    {
        $old = $order->items->map(fn ($i) => [
            'product_id' => $i->product_id, 'price' => $i->price, 'quantity' => $i->quantity,
        ])->all();
        $kept = ['tax' => (float) $order->tax, 'rate' => (float) $order->tax_rate, 'details' => $order->tax_details, 'source' => 'kept'];

        if ($this->fingerprint($old, (float) $order->discount) === $this->fingerprint($lines, $discount)) {
            return $kept;
        }

        $quote = $this->quote([
            'country' => $order->shipping_country,
            'state' => $order->shipping_state,
            'city' => $order->shipping_city,
            'postalCode' => $order->shipping_zip_code,
            'addressLine1' => $order->shipping_street_address,
        ], $lines, $discount);

        if ($quote['source'] === 'local' && $quote['tax'] <= 0 && $kept['tax'] > 0) {
            throw new \DomainException(self::UNAVAILABLE);
        }

        return $quote;
    }

    /** What is saved in orders.tax_details: Stripe's breakdown and one row per product. */
    public static function details(array $result, array $lines): ?array
    {
        if (empty($result['tax_items'])) {
            return $result['tax_breakdown'] ?? null;
        }

        return [
            'breakdown' => $result['tax_breakdown'] ?? [],
            'items' => array_map(fn ($row, $line) => $row + [
                'variant_id' => $line['variant_id'] ?? null,
                'name' => Str::limit((string) ($line['name'] ?? ''), 120),
            ], $result['tax_items'], array_values($lines)),
        ];
    }

    private function taxableBase(array $lines, float $discount): float
    {
        $subtotal = array_sum(array_map(fn ($l) => round((float) $l['price'], 2) * (int) $l['quantity'], $lines));

        return max(0.0, round($subtotal - $discount, 2));
    }

    private function fingerprint(array $lines, float $discount): string
    {
        $rows = array_map(fn ($l) => sprintf('%d|%.2f|%d', $l['product_id'], $l['price'], $l['quantity']), $lines);
        sort($rows);

        return implode(';', $rows) . sprintf('#%.2f', $discount);
    }
}
