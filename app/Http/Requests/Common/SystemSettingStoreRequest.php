<?php

namespace App\Http\Requests\Common;

use App\Support\SettingKeys;
use Illuminate\Foundation\Http\FormRequest;

class SystemSettingStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            '*' => 'required|array',
            '*.key' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                // has_* are the "a secret is saved" flags of our own answer; the controller skips them.
                if (is_string($value) && !str_starts_with($value, 'has_') && !SettingKeys::isSystemKey($value)) {
                    $fail("The setting \"{$value}\" cannot be changed here.");
                }
            }],
            '*.value' => 'required|string',
        ];
    }
}
