<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class UserUpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|string|max:255',
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[+0-9(][0-9\s\-()]{5,19}$/'],
            'notes' => 'nullable|string|max:1000',
        ];
    }
}
