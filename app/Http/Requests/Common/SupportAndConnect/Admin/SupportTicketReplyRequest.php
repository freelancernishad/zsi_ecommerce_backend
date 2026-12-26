<?php

namespace App\Http\Requests\Common\SupportAndConnect\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupportTicketReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reply' => 'required|string',
            // Customers use the same form, but only staff set the status.
            'status' => [auth()->guard('admin')->check() ? 'required' : 'nullable', 'string', 'in:open,closed,pending,replay'],
            // Only a message of the same ticket can be answered.
            'reply_id' => ['nullable', 'integer', Rule::exists('support_ticket_replies', 'id')->where('support_ticket_id', $this->route('ticket'))],
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf,docx|max:2048',
        ];
    }
}
