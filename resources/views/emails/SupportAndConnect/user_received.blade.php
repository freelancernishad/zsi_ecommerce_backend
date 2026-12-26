@extends('emails.layout')

@section('title', 'Message Received - ' . ($storeName ?? config('app.name')))

@section('content')
    <div style="text-align: center; margin-bottom: 20px;">
        <span style="font-size: 36px;">✉️</span>
        <h1>Contact Message Received</h1>
    </div>

    <p>Hello,</p>
    <p>Thank you for reaching out to <strong>{{ $storeName ?? config('app.name') }}</strong>! We have received your inquiry and our team will get back to you shortly.</p>

    <p>If you did not write to us, you can ignore this email.</p>

    <p>We appreciate your patience and look forward to assisting you.</p>

    <p>Best regards,<br>The <strong>{{ $storeName ?? config('app.name') }}</strong> Support Team</p>
@endsection
