<?php

namespace App\Http\Requests\Common\AllowedOrigin;

use App\Http\Middleware\VerifyCookieAuthOrigin;
use Illuminate\Foundation\Http\FormRequest;

class AllowedOriginStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $origin = $this->input('origin_url');
        if (is_string($origin)) {
            $this->merge([
                'origin_url' => VerifyCookieAuthOrigin::normaliseOrigin($origin) ?? trim($origin),
            ]);
        }
    }

    public function rules(): array
    {
        $id = $this->route('id');
        return [
            'origin_url' => [
                'required',
                'string',
                'not_in:*',
                'url',
                'regex:#^https?://[A-Za-z0-9.-]+(?::\d{1,5})?$#',
                'unique:allowed_origins,origin_url' . ($id ? ',' . $id : ''),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'origin_url.not_in' => 'Wildcard "*" is not allowed. Please enter a specific origin such as https://admin.example.com.',
            'origin_url.url' => 'Please enter a valid origin URL or domain name (e.g. https://admin.example.com).',
            'origin_url.regex' => 'Origin must be scheme://host[:port] with no path or trailing slash.',
        ];
    }
}
