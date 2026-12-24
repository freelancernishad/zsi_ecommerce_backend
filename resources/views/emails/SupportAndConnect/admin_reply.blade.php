@extends('emails.layout')

@section('title', 'Reply to your message - ' . ($storeName ?? config('app.name')))

@section('content')
    <h1>Reply to your message</h1>

    <p>Hello <strong>{{ $name }}</strong>,</p>
    <p style="white-space: pre-line;">{{ $reply_message }}</p>

    <div class="info-box">
        <h3 style="font-size: 16px; margin-bottom: 14px; border-bottom: 1px solid #e2e8f0; padding-bottom: 8px;">Your message</h3>
        <table>
            <tr>
                <td class="label">Subject</td>
                <td class="value">{{ $original_subject }}</td>
            </tr>
            <tr>
                <td class="label" style="vertical-align: top; padding-top: 10px;">Message</td>
                <td class="value" style="font-weight: normal; text-align: left; padding-top: 10px; white-space: pre-line; color: #475569;">{{ $original_message }}</td>
            </tr>
        </table>
    </div>

    <p>Best regards,<br>The <strong>{{ $storeName ?? config('app.name') }}</strong> Support Team</p>
@endsection
