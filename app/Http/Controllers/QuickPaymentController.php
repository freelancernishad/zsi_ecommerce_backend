<?php

namespace App\Http\Controllers;

use App\Models\QuickPayment;
use App\Models\SiteSetting;
use App\Services\TenantDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Log;
use Stripe\Stripe;
use Stripe\Checkout\Session as StripeSession;

class QuickPaymentController extends Controller
{
    /**
     * Get configured Stripe secret key from DB, config, or env.
     */
    private function getStripeSecretKey()
    {
        return SiteSetting::where('key', 'stripe_secret_key')->value('value')
            ?: config('services.stripe.secret')
            ?: config('services.stripe.env_secret');
    }

    /**
     * Verify Stripe session strictly matches this Quick Payment record (#18).
     */
    public static function receiptToken($payment): string
    {
        // All stores share the application key, so the store is part of the signed text.
        return hash_hmac('sha256', 'qp:' . \App\Services\TenantDatabaseManager::currentDatabase() . ':' . $payment->id, (string) config('app.key'));
    }
    private function minimalData($payment, bool $withReceipt = false): array
    {
        $data = ['id' => $payment->id, 'status' => $payment->status, 'amount' => $payment->amount, 'currency' => $payment->currency];
        if ($withReceipt && $payment->status === 'completed') {
            // Only reached after the Stripe session or receipt token was verified.
            $data['name'] = $payment->name;
            $data['reason'] = $payment->reason;
            $data['receipt_token'] = self::receiptToken($payment);
            $data['invoice_url'] = url('/api/quick-payments/invoice/' . $payment->id . '?token=' . $data['receipt_token']);
            $data['invoice_pdf_url'] = url('/api/quick-payments/invoice/' . $payment->id . '/pdf?download=1&token=' . $data['receipt_token']);
        }
        return $data;
    }
    /**
     * Metadata as a plain array. Casting a real Stripe object with (array)
     * exposes its internals instead of the keys, so use toArray() there.
     */
    private function sessionMetadata($session): array
    {
        $metadata = $session->metadata ?? null;
        if (is_object($metadata) && method_exists($metadata, 'toArray')) {
            return $metadata->toArray();
        }

        return (array) $metadata;
    }

    private function sessionMatchesPayment($payment, $session): bool
    {
        if (!$payment || !$session) {
            return false;
        }
        $metadata = $this->sessionMetadata($session);
        $expectedAmount = (int) round(((float) $payment->amount) * 100);

        return ($session->payment_status ?? null) === 'paid'
            && (string) ($metadata['payment_id'] ?? '') === (string) $payment->id
            && (int) ($session->amount_total ?? 0) === $expectedAmount
            && strtoupper((string) ($session->currency ?? '')) === strtoupper((string) $payment->currency);
    }

    /**
     * Store a new quick payment request and initiate Stripe Checkout.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'reason' => 'required|string|max:2000',
            'amount' => 'required|numeric|min:1|max:1000000',
            'payment_method' => 'nullable|string|max:50',
            'currency' => 'nullable|string|in:USD,usd',
        ]);

        $currency = strtoupper($validated['currency'] ?? 'USD');
        
        // Determine exact frontend URL from request input, Origin header, or Referer header
        $referer = $request->header('Referer');
        $refererOrigin = null;
        if ($referer) {
            $parsed = parse_url($referer);
            if (isset($parsed['scheme']) && isset($parsed['host'])) {
                $refererOrigin = $parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            }
        }

        $candidate = $request->input('frontend_url') ?: $request->header('Origin') ?: $refererOrigin;
        $frontendUrl = rtrim(
            ($candidate && \App\Support\SafeUrl::isAllowed($candidate, $request)) ? $candidate
            : (config('app.frontend_url') ?: url('/')),
            '/'
        );
        
        $selectedMethod = strtolower($validated['payment_method'] ?? 'stripe');

        // 1. Create initial payment record
        $payment = QuickPayment::create([
            'name' => $validated['name'],
            'email' => !empty($validated['email']) ? $validated['email'] : 'N/A',
            'reason' => $validated['reason'],
            'amount' => $validated['amount'],
            'currency' => $currency,
            'status' => 'pending',
            'payment_method' => $selectedMethod,
            'transaction_id' => null,
        ]);

        $secretKey = $this->getStripeSecretKey();

        $isStripeMethod = in_array($selectedMethod, ['stripe', 'stripe_card', 'stripe_checkout', 'card']);

        if ($isStripeMethod && $secretKey) {
            try {
                Stripe::setApiKey($secretKey);

                $sessionData = [
                    'payment_method_types' => ['card'],
                    'line_items' => [[
                        'price_data' => [
                            'currency' => strtolower($currency),
                            'product_data' => [
                                'name' => 'Quick Payment - ' . Str::limit($validated['reason'], 40),
                                'description' => 'Payer: ' . $validated['name'],
                            ],
                            'unit_amount' => (int) round($validated['amount'] * 100),
                        ],
                        'quantity' => 1,
                    ]],
                    'mode' => 'payment',
                    'success_url' => $frontendUrl . '/payment?success=true&session_id={CHECKOUT_SESSION_ID}&payment_id=' . $payment->id,
                    'cancel_url' => $frontendUrl . '/payment?canceled=true',
                    'metadata' => array_merge([
                        'payment_id' => (string) $payment->id,
                        'type' => 'quick_payment',
                        'customer_name' => $validated['name'],
                    ], TenantDatabaseManager::metadataForCurrentTenant($request)),
                ];

                if (!empty($validated['email']) && filter_var($validated['email'], FILTER_VALIDATE_EMAIL)) {
                    $sessionData['customer_email'] = $validated['email'];
                }

                $session = StripeSession::create($sessionData);

                $payment->update(['transaction_id' => $session->id]);

                return response()->json([
                    'success' => true,
                    'message' => 'Stripe checkout session created.',
                    'checkout_url' => $session->url,
                    'session_id' => $session->id,
                    'data' => $this->minimalData($payment),
                ], 201);
            } catch (\Exception $e) {
                Log::error('Stripe Checkout Creation Error: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create Stripe payment session.',
                ], 502);
            }
        }

        // Never mark a Quick Payment as completed without a verified payment gateway session (#18)
        return response()->json([
            'success' => false,
            'message' => 'Payment gateway is not configured or unavailable.',
        ], 422);
    }

    /**
     * Verify Stripe Checkout Session when returning from Stripe hosted checkout.
     */
    public function verifySession(Request $request)
    {
        $sessionId = $request->input('session_id');
        $paymentId = $request->input('payment_id');
        $token = (string) $request->input('token', '');
        if (!$sessionId && !$token) {
            return response()->json(['success' => false, 'message' => 'Missing session parameters.'], 400);
        }
        $payment = null;
        if ($sessionId) $payment = QuickPayment::where('transaction_id', $sessionId)->first();
        if (!$payment && $paymentId) $payment = QuickPayment::find($paymentId);
        if (!$payment) return response()->json(['success' => false, 'message' => 'Payment record not found.'], 404);

        $tokenOk = $token !== '' && $payment->status === 'completed'
            && hash_equals(self::receiptToken($payment), $token);
        $sessionOk = false;
        // A merely-known session id proves nothing: success requires a
        // Stripe-verified paid session (below) or an already-completed
        // payment whose stored transaction matches.
        if ($sessionId && $payment->status === 'completed' && ($payment->transaction_id === $sessionId)) $sessionOk = true;
        // After completion transaction_id becomes the payment_intent; verify via Stripe metadata.
        $secretKey = $this->getStripeSecretKey();
        if ($sessionId && $secretKey && !$tokenOk) {
            try {
                Stripe::setApiKey($secretKey);
                $session = StripeSession::retrieve($sessionId);
                if ($this->sessionMatchesPayment($payment, $session)) {
                    $sessionOk = true;
                    if ($payment->status !== 'completed') {
                        $payment->update(['status' => 'completed', 'transaction_id' => $session->payment_intent ?? $session->id]);
                    }
                }
            } catch (\Exception $e) {
                Log::error('Stripe Session Verification Error: ' . $e->getMessage());
            }
        }
        if (!$tokenOk && !$sessionOk) {
            return response()->json(['success' => false, 'message' => 'Payment verification failed.'], 403);
        }
        return response()->json([
            'success' => true,
            'message' => 'Payment verification status updated.',
            'data' => $this->minimalData($payment->fresh(), true),
        ]);
    }

    /**
     * Dedicated Webhook handler for Quick Payment Stripe events.
     */
    public function webhook(Request $request)
    {
        $payload = $request->getContent();
        $rawPayload = json_decode((string) $payload, true);
        if (is_array($rawPayload)) {
            $tenantMeta = TenantDatabaseManager::extractTenantMetadataFromPayload($rawPayload);
            TenantDatabaseManager::switchByDomainOrDatabase(
                $tenantMeta['tenant_domain'],
                $tenantMeta['tenant_db']
            );
        }

        $sigHeader = $request->header('Stripe-Signature');
        $secretKey = $this->getStripeSecretKey();
        $webhookSecret = SiteSetting::where('key', 'stripe_webhook_secret')->value('value')
            ?: config('services.stripe.webhook')
            ?: config('services.stripe.env_webhook');

        if ($secretKey) {
            Stripe::setApiKey($secretKey);
        }

        $event = null;

        if ($webhookSecret && $sigHeader) {
            try {
                $event = \Stripe\Webhook::constructEvent($payload, $sigHeader, $webhookSecret);
            } catch (\Exception $e) {
                Log::error('Quick Payment Webhook Signature Error: ' . $e->getMessage());
                return response()->json(['error' => 'Invalid signature'], 400);
            }
        } elseif (app()->runningUnitTests() && !$webhookSecret && !$sigHeader) {
            $data = is_array($rawPayload) ? $rawPayload : json_decode($payload, true);
            $event = is_array($data) ? json_decode(json_encode($data)) : null;
        } else {
            Log::warning('Quick Payment Webhook rejected: missing webhook secret or Stripe-Signature header.');
            return response()->json(['error' => 'Webhook signature verification failed'], 400);
        }

        if ($event && isset($event->type)) {
            if (in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
                $session = is_array($event->data) ? (object) ($event->data['object'] ?? []) : $event->data->object;
                $metadata = $this->sessionMetadata($session);
                $paymentId = $metadata['payment_id'] ?? null;
                $sessionId = $session->id ?? null;

                $payment = null;
                if ($sessionId) {
                    $payment = QuickPayment::where('transaction_id', $sessionId)->first();
                }
                if (!$payment && $paymentId) {
                    $payment = QuickPayment::find($paymentId);
                }

                if ($payment && $payment->status !== 'completed') {
                    if ($this->sessionMatchesPayment($payment, $session)) {
                        $payment->update([
                            'status' => 'completed',
                            'transaction_id' => $session->payment_intent ?? $session->id,
                        ]);
                        Log::info("Quick Payment #{$payment->id} marked completed via webhook.");
                    } else {
                        Log::warning('Quick Payment webhook mismatch — not completed', [
                            'payment_id' => $payment->id,
                            'session_id' => $sessionId,
                            'event_type' => $event->type,
                            'payment_status' => $session->payment_status ?? null,
                            'amount_total' => $session->amount_total ?? null,
                        ]);
                    }
                }
            } elseif ($event->type === 'checkout.session.async_payment_failed') {
                $session = is_array($event->data) ? (object) ($event->data['object'] ?? []) : $event->data->object;
                Log::warning('Quick Payment async payment failed', [
                    'session_id' => $session->id ?? null,
                ]);
            }
        }

        return response()->json(['status' => 'success']);
    }

    /**
     * Display a listing of quick payments for Admin with reports.
     */
    public function adminIndex(Request $request)
    {
        $query = QuickPayment::query();

        // Search filter
        if ($request->filled('search')) {
            $search = addcslashes((string) $request->input('search'), '\\%_');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('reason', 'like', "%{$search}%")
                  ->orWhere('transaction_id', 'like', "%{$search}%");
            });
        }

        // Status filter: Default to 'all' unless a specific status is requested (#52)
        $status = $request->input('status', 'all');
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        // Date range filters
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->input('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->input('end_date'));
        }

        // Compute report summary before pagination
        $completedQuery = (clone $query)->where('status', 'completed');
        $pendingQuery = (clone $query)->where('status', 'pending');
        
        $totalCount = (clone $query)->count();
        $completedCount = $completedQuery->count();
        $pendingCount = $pendingQuery->count();
        $totalAmount = $completedQuery->sum('amount');
        $averageAmount = $completedCount > 0 ? round($totalAmount / $completedCount, 2) : 0;

        $perPage = max(1, min(200, (int) $request->input('per_page', 15)));
        $payments = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json([
            'id' => 'quick-payments-report',
            'payments' => $payments,
            'summary' => [
                'total_count' => $totalCount,
                'completed_count' => $completedCount,
                'pending_count' => $pendingCount,
                'total_amount' => round($totalAmount, 2),
                'average_amount' => $averageAmount,
                'currency' => 'USD',
            ],
        ]);
    }

    /**
     * Export quick payment reports as CSV for Admin.
     */
    public function exportCsv(Request $request)
    {
        $query = QuickPayment::query();

        if ($request->filled('search')) {
            $search = addcslashes((string) $request->input('search'), '\\%_');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('reason', 'like', "%{$search}%")
                  ->orWhere('transaction_id', 'like', "%{$search}%");
            });
        }

        $status = $request->input('status', 'all');
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $payments = $query->orderBy('created_at', 'desc')->get();

        $csvHeader = ['ID', 'Transaction ID', 'Name', 'Email', 'Reason', 'Amount (USD)', 'Payment Method', 'Status', 'Date'];
        
        $callback = function () use ($payments, $csvHeader) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $csvHeader);

            foreach ($payments as $payment) {
                fputcsv($file, array_map([\App\Services\HtmlSanitizer::class, 'csvCell'], [
                    $payment->id,
                    $payment->transaction_id ?? 'N/A',
                    $payment->name,
                    $payment->email,
                    $payment->reason,
                    '$' . number_format($payment->amount, 2),
                    strtoupper($payment->payment_method),
                    ucfirst($payment->status),
                    $payment->created_at ? $payment->created_at->format('Y-m-d H:i:s') : '',
                ]));
            }
            fclose($file);
        };

        $filename = 'Quick_Payments_Report_' . date('Y-m-d_H-i-s') . '.csv';

        return Response::stream($callback, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename={$filename}",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ]);
    }

    private function authorizeInvoiceAccess(QuickPayment $payment): void
    {
        // Staff of this store only: a login of another store has the other store in its token.
        if (auth('admin')->check()
            && auth('admin')->user()->hasRole('admin', 'super_admin')
            && auth('admin')->payload()->get('tenant_db') === \App\Services\TenantDatabaseManager::currentDatabase()) {
            return;
        }

        $providedToken = (string) request()->query('token', '');
        $expectedToken = self::receiptToken($payment);

        if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            abort(401, 'Unauthorized invoice access.');
        }
    }

    /**
     * Render a printable PDF invoice view for a quick payment record.
     */
    public function showInvoice($id)
    {
        $payment = QuickPayment::findOrFail($id);
        $this->authorizeInvoiceAccess($payment);
        
        if (request()->has('pdf') || request()->has('download')) {
            return $this->downloadPdf($id);
        }

        return view('payment.quick-invoice', compact('payment'));
    }

    /**
     * Generate and stream/download a direct PDF file using laravel-dompdf.
     */
    public function downloadPdf($id)
    {
        $payment = QuickPayment::findOrFail($id);
        $this->authorizeInvoiceAccess($payment);
        
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('payment.quick-invoice-pdf', compact('payment'))
            ->setPaper('a4', 'portrait');

        $filename = 'Invoice_' . ($payment->transaction_id ?? ('PAY-' . $payment->id)) . '.pdf';

        if (request()->has('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    /**
     * Remove the specified quick payment.
     */
    public function destroy($id)
    {
        $payment = QuickPayment::findOrFail($id);
        $payment->delete();

        return response()->json([
            'success' => true,
            'message' => 'Payment record deleted successfully.',
        ]);
    }
}
