<?php
namespace Tests\Feature\Adversarial;

use App\Models\Order;
use App\Models\SiteSetting;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Issues 17, 68, 79, 128 and 129: what the shop and the ZSI Pay server send each other. */
class ZsiPayAuditTest extends TestCase
{
    use AdversarialHarness;

    private const SECRET = 'zsi-test-webhook-secret';

    /** @var string[] */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Mail::fake();
        foreach (['zsi_pay_enabled' => '1', 'zsi_pay_api_key' => 'test-key', 'zsi_pay_api_secret' => 'test-secret', 'zsi_pay_webhook_secret' => self::SECRET] as $key => $value) {
            SiteSetting::setValue($key, $value, 'payments');
        }
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->log[] = $event->message . ' ' . json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
    }

    private function zsiOrder(float $total): Order
    {
        return $this->makeOrder(['total' => $total, 'payment_method' => 'zsi_pay', 'payment_gateway' => 'zsipay', 'shipping_email' => 'private@example.com']);
    }

    private function webhook(string $body, array $headers)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/api/payment/zsipay/webhook', [], [], [], $server, $body);
    }

    private function signed(string $body, ?int $time = null): array
    {
        $time = (string) ($time ?? now()->getTimestampMs());

        return ['zsi-pay-webhook-id' => 'msg_1', 'zsi-pay-webhook-timestamp' => $time,
            'zsi-pay-webhook-signature' => hash_hmac('sha256', $time . '.' . $body, self::SECRET)];
    }

    private function paidBody(Order $order, float $amount): string
    {
        return json_encode(['type' => 'payment.succeeded', 'data' => [
            'payment_status' => 'succeeded', 'amount' => $amount, 'currency' => 'USD', 'tracking_id' => 'trk_' . $order->id,
            'merchant_transaction_id' => $order->order_number, 'customer_email' => 'private@example.com',
            'metadata' => ['order_id' => (string) $order->id, 'order_number' => $order->order_number],
        ]]);
    }

    /** The same fixed value is tested in zsi-pay-server. */
    public function test_the_signature_is_the_one_of_the_payment_server(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestampMs(1766620800000));
        $body = '{"type":"payment.succeeded","data":{"payment_status":"succeeded","amount":49.99}}';
        $headers = ['zsi-pay-webhook-timestamp' => '1766620800000',
            'zsi-pay-webhook-signature' => '16b480105a1b88bd04943eec549c5fe446547fe860f45b4d8ec149a130877f36'];
        // Accepted, and only then the missing order number is noticed.
        $this->webhook($body, $headers)->assertStatus(400);
        $this->webhook($body . ' ', $headers)->assertStatus(401);
        Carbon::setTestNow();
    }

    public function test_only_a_fresh_and_rightly_signed_message_marks_an_order_paid(): void
    {
        $order = $this->zsiOrder(49.99);
        $body = $this->paidBody($order, 49.99);
        $good = $this->signed($body);
        $bodyOnly = hash_hmac('sha256', $body, self::SECRET);
        $refused = [
            'nothing' => [],
            'old header names' => ['X-ZSI-Signature' => $bodyOnly, 'X-Webhook-Signature' => $bodyOnly, 'X-Signature' => 'sha256=' . $bodyOnly],
            'hash of the body only' => ['zsi-pay-webhook-signature' => $bodyOnly] + $good,
            'no time' => array_diff_key($good, ['zsi-pay-webhook-timestamp' => 1]),
            'other time' => ['zsi-pay-webhook-timestamp' => (string) (now()->getTimestampMs() + 1000)] + $good,
            'too old' => $this->signed($body, now()->subMinutes(6)->getTimestampMs()),
            'from the future' => $this->signed($body, now()->addMinutes(6)->getTimestampMs()),
        ];
        foreach ($refused as $case => $headers) {
            $this->assertSame(401, $this->webhook($body, $headers)->status(), $case);
        }
        $this->assertSame('pending', $order->fresh()->payment_status);

        $this->webhook($body, $good)->assertOk();
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_cents_are_charged_and_checked_exactly(): void
    {
        foreach ([36.39, 19.99, 120.00] as $total) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*/v1/payments' => Http::response(['data' => ['payment_url' => 'https://pay.example.test/p/1', 'tracking_id' => 'trk_1']])]);
            $order = $this->zsiOrder($total);
            $this->postJson('/api/payment/zsipay/checkout', [
                'order_id' => $order->id, 'order_number' => $order->order_number,
                'success_url' => 'http://goldenmarkstore.com/checkout/success', 'cancel_url' => '/checkout?cancelled=1',
            ])->assertOk();
            Http::assertSent(function ($request) use ($total) {
                return (float) $request['items'][0]['price'] === $total && $request['currency'] === 'USD'
                    && !str_starts_with($request['success_url'], '/') && !str_starts_with($request['cancel_url'], '/')
                    && $this->isSafeReturn($request['success_url']) && $this->isSafeReturn($request['cancel_url']);
            });

            $short = $this->paidBody($order, round($total - 0.01, 2));
            $this->webhook($short, $this->signed($short))->assertOk();
            $this->assertSame('pending', $order->fresh()->payment_status, "one cent less than {$total}");

            // The same comparison when the shop asks the payment server itself.
            $answer = fn (float $paid) => ['data' => ['status' => 'succeeded', 'amount' => $paid, 'tracking_id' => 'trk_v' . $order->id,
                'merchant_transaction_id' => $order->order_number, 'metadata' => ['order_id' => $order->id, 'order_number' => $order->order_number]]];
            foreach ([round($total - 0.01, 2) => 'pending', (string) $total => 'paid'] as $paid => $state) {
                Http::swap(new \Illuminate\Http\Client\Factory());
                Http::fake(['*' => Http::response($answer((float) $paid))]);
                $this->getJson("/api/payment/zsipay/verify/{$order->order_number}")->assertOk();
                $this->assertSame($state, $order->fresh()->payment_status, "{$paid} of {$total}");
            }
        }
    }

    private function isSafeReturn(string $url): bool
    {
        return str_starts_with($url, 'https://') || in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
    }

    public function test_the_log_has_no_customer_data(): void
    {
        $order = $this->zsiOrder(25.50);
        Http::fake(['*' => Http::response(['message' => 'refused', 'data' => ['customer_email' => 'private@example.com']], 422)]);
        $this->postJson('/api/payment/zsipay/checkout', ['order_id' => $order->id, 'order_number' => $order->order_number])->assertStatus(422);
        $this->getJson("/api/payment/zsipay/verify/{$order->order_number}");
        $body = $this->paidBody($order, 25.50);
        $this->webhook($body, $this->signed($body))->assertOk();

        $log = implode("\n", $this->log);
        $this->assertStringContainsString($order->order_number, $log);
        $this->assertStringNotContainsString('private@example.com', $log);
        $this->assertStringNotContainsString('test-secret', $log);
    }

    public function test_errors_give_the_customer_a_number_and_the_details_only_to_the_log(): void
    {
        $order = $this->zsiOrder(25.50);
        Http::fake(fn () => throw new \RuntimeException('cURL error 7: 10.0.0.5 port 5000 refused'));
        $answer = $this->postJson('/api/payment/zsipay/checkout', ['order_id' => $order->id, 'order_number' => $order->order_number]);
        $answer->assertStatus(500);
        $this->assertStringNotContainsString('10.0.0.5', $answer->getContent());
        $this->assertSame(1, preg_match('/Reference: ([A-Z0-9]{8})/', $answer->json('message'), $found));
        $this->assertStringContainsString("[{$found[1]}] cURL error 7", implode("\n", $this->log));
    }
}
