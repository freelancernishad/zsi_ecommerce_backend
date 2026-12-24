<?php
namespace App\Mail;
use App\Models\Order;
use App\Providers\AppServiceProvider;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
class OrderShippedMail extends Mailable {
    use Queueable, SerializesModels;
    public Order $order; public string $customerName; public string $trackOrderUrl; public string $storeName;
    public function __construct(Order $order) {
        $order->loadMissing(['items.product','items.variant','user']);
        $this->order = $order;
        $branding = AppServiceProvider::resolveEmailBranding();
        $this->storeName = $branding['storeName'];
        $base = rtrim($branding['storeUrl'] !== '' ? $branding['storeUrl'] : (string) config('app.url'), '/');
        $this->trackOrderUrl = $base . '/track-order?order_number=' . urlencode(ltrim((string) $order->order_number, '#')) . '&email=' . urlencode((string) ($order->shipping_email ?? ''));
        $name = trim(($order->shipping_first_name ?? '') . ' ' . ($order->shipping_last_name ?? ''));
        $this->customerName = $name !== '' ? $name : ($order->user?->name ?: 'Valued Customer');
    }
    public function build() {
        return $this->view('emails.orders.shipped')
            ->subject('Your order #' . $this->order->order_number . ' has shipped - ' . $this->storeName)
            ->with(['order'=>$this->order,'customerName'=>$this->customerName,'trackOrderUrl'=>$this->trackOrderUrl,'storeName'=>$this->storeName]);
    }
}
