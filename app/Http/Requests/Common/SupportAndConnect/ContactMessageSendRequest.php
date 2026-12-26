<?php

namespace App\Http\Requests\Common\SupportAndConnect;

use Illuminate\Foundation\Http\FormRequest;

class ContactMessageSendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'full_name' => 'required|string|max:100',
            'email'     => 'required|email|max:255',
            'subject'   => 'required|string|max:150',
            'message'   => 'required|string|max:5000',
        ];
    }
}
