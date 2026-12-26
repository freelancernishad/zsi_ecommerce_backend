<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\SiteSetting;
use App\Services\Gateways\StripeWebhookService;
use App\Services\OrderPaymentClaim;
use App\Services\TenantDatabaseManager;
use App\Services\TenantSettingsLoader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcileStripeOrdersCommand extends Command
{
    protected $signature = 'orders:reconcile-stripe
        {--hours=48 : How many hours back to inspect PaymentIntents}
        {--fix : Mark matching pending orders as paid (otherwise report only)}
        {--tenant= : Specific tenant domain or database name}
        {--all-tenants : Run across all configured tenant databases}';

    protected $description = 'Reconcile Stripe charges against orders; report/fix paid intents whose orders are not marked paid';

    public function handle(): int
    {
        if ($this->option('all-tenants')) {
            foreach (TenantDatabaseManager::allowedDatabases() as $db) {
                $this->info("Switching to tenant DB: {$db}");
                TenantDatabaseManager::switchToDatabase($db);
                TenantSettingsLoader::applyForCurrentTenant();
                $this->reconcileActiveTenant();
            }
            return self::SUCCESS;
        }
        if ($tenant = $this->option('tenant')) {
            if (!TenantDatabaseManager::switchByDomainOrDatabase($tenant, $tenant)) {
                $this->error("No matching whitelisted tenant found for: {$tenant}");
                return self::FAILURE;
            }
            TenantSettingsLoader::applyForCurrentTenant();
        }
        $this->reconcileActiveTenant();
        return self::SUCCESS;
    }

    private function reconcileActiveTenant(): void
    {
        $secret = SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret')
            ?: config('services.stripe.env_secret');
        if (!$secret) {
            $this->warn('Stripe secret not configured for this tenant — skipped.');
            return;
        }
        \Stripe\Stripe::setApiKey($secret);

        $currentDb = TenantDatabaseManager::currentDatabase();
        $since = now()->subHours(max(1, (int) $this->option('hours')))->timestamp;
        $fix = (bool) $this->option('fix');
        $orphans = 0;
        $fixed = 0;
        $mismatched = 0;

        $intents = \Stripe\PaymentIntent::all([
            'created' => ['gte' => $since],
            'limit' => 100,
            'expand' => ['data.latest_charge'],
        ]);
        foreach ($intents->autoPagingIterator() as $pi) {
            if ($pi->status !== 'succeeded' || !empty($pi->invoice)) {
                continue;
            }
            // Money that was sent back in Stripe pays nothing and needs no second refund.
            $charge = $pi->latest_charge ?? null;
            if (is_object($charge) && (!empty($charge->refunded) || (int) ($charge->amount_refunded ?? 0) > 0)) {
                $this->line("Skipped {$pi->id}: all or part of this payment was sent back in Stripe.");
                continue;
            }
            $meta = isset($pi->metadata) ? (array) $pi->metadata->toArray() : [];
            if (($meta['type'] ?? null) === 'quick_payment' || !empty($meta['payment_id'])) {
                continue;
            }
            if (!empty($meta['tenant_db']) && $meta['tenant_db'] !== $currentDb) {
                continue;
            }

            $order = null;
            if (!empty($meta['order_id'])) {
                $order = Order::find($meta['order_id']);
                // The same number can exist in another store: the order number must match too.
                if ($order && !empty($meta['order_number']) && $meta['order_number'] !== $order->order_number) {
                    $order = null;
                }
            }
            if (!$order) {
                $order = Order::where('transaction_id', $pi->id)->first();
            }
            if (!$order) {
                $orphans++;
                Log::warning('Reconcile: Stripe charge without order', [
                    'tenant_db' => $currentDb,
                    'payment_intent' => $pi->id,
                    'amount' => $pi->amount,
                    'currency' => $pi->currency,
                    'email' => $meta['email'] ?? null,
                    'order_id_meta' => $meta['order_id'] ?? null,
                ]);
                $this->warn("ORPHAN charge {$pi->id} amount={$pi->amount} email=" . ($meta['email'] ?? '-'));
                continue;
            }
            if ($order->payment_status === 'paid') {
                if (OrderPaymentClaim::isDifferentPayment($order, [$pi->id])) {
                    $this->warn("SECOND payment for paid order #{$order->id} ({$order->order_number}) pi={$pi->id}");
                    if ($fix) {
                        app(StripeWebhookService::class)->markOrderPaidFromStripe(
                            ['order_id' => (string) $order->id, 'order_number' => $order->order_number],
                            $pi->id,
                            'reconciliation command',
                            ['stripe_payment_intent_id' => $pi->id],
                            (int) ($pi->amount_received ?? $pi->amount ?? 0),
                            $pi->currency ?? null
                        );
                    }
                }
                continue;
            }
            $expectedCents = (int) round(((float) $order->total) * 100);
            if ((int) $pi->amount < max(0, $expectedCents - 1)) {
                $mismatched++;
                Log::warning('Reconcile: paid amount below order total', [
                    'tenant_db' => $currentDb,
                    'order_id' => $order->id,
                    'payment_intent' => $pi->id,
                    'pi_amount' => $pi->amount,
                    'expected_cents' => $expectedCents,
                ]);
                continue;
            }
            $mismatched++;
            $this->warn("UNPAID order #{$order->id} ({$order->order_number}) status={$order->payment_status} pi={$pi->id}");
            if ($fix) {
                app(StripeWebhookService::class)->markOrderPaidFromStripe(
                    ['order_id' => (string) $order->id, 'order_number' => $order->order_number],
                    $pi->id,
                    'reconciliation command',
                    ['stripe_payment_intent_id' => $pi->id],
                    (int) ($pi->amount_received ?? $pi->amount ?? 0),
                    $pi->currency ?? null
                );
                $fixed++;
            }
        }

        $stalePending = Order::where('payment_status', 'pending')
            ->where('payment_gateway', 'stripe')
            ->whereNull('transaction_id')
            ->where('created_at', '<', now()->subDay())
            ->count();

        $this->info("Tenant {$currentDb}: orphans={$orphans} unpaid-mismatch={$mismatched} fixed={$fixed} stale-pending={$stalePending}");
        if ($orphans > 0 || ($mismatched > $fixed)) {
            Log::warning('Reconcile: unresolved Stripe/order mismatches', [
                'tenant_db' => $currentDb,
                'orphans' => $orphans,
                'unpaid_mismatch' => $mismatched,
                'fixed' => $fixed,
            ]);
        }
    }
}
