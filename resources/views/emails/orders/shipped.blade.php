@extends('emails.layout')
@section('title', 'Order Shipped #' . $order->order_number)
@section('content')
    <h1>Your order has shipped!</h1>
    <p>Hi <strong>{{ $customerName }}</strong>,</p>
    <p>Good news - your order <strong>#{{ $order->order_number }}</strong> from <strong>{{ $storeName }}</strong> is on its way.</p>
    <div class="info-box">
        <table>
            <tr><td class="label">Order Number</td><td class="value">#{{ $order->order_number }}</td></tr>
            @if($order->courier_name)<tr><td class="label">Carrier</td><td class="value">{{ $order->courier_name }}</td></tr>@endif
            @if($order->tracking_number)<tr><td class="label">Tracking Number</td><td class="value">{{ $order->tracking_number }}</td></tr>@endif
        </table>
    </div>
    @if($order->tracking_url)
        <p><a href="{{ $order->tracking_url }}">Track your parcel with the carrier</a></p>
    @endif
    <p><a href="{{ $trackOrderUrl }}">Track your order</a></p>
    <p>Thank you for shopping with us.</p>
@endsection
