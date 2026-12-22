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
                'url',
                'regex:#^https?://[A-Za-z0-9.-]+(?::\d{1,5})?$#',
                'unique:allowed_origins,origin_url' . ($id ? ',' . $id : ''),
            ],
        ];
    }
}
