<?php

namespace App\Http\Requests\Admin\Coupon;

use Illuminate\Foundation\Http\FormRequest;

class AdminCouponStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code')) {
            $this->merge(['code' => \App\Models\Coupon\Coupon::normalizeCode((string) $this->input('code'))]);
        }
    }

    public function rules(): array
    {
        $id = $this->route('id');
        // Editing a legacy coupon only to switch it OFF must always pass.
        $deactivating = $id && !$this->boolean('is_active');
        return [
            'code' => [
                'required',
                'string',
                'unique:coupons,code' . ($id ? ',' . $id : ''),
                function ($attribute, $value, $fail) use ($deactivating) {
                    if (!$deactivating && in_array(strtoupper(trim((string) $value)), \App\Models\Coupon\Coupon::BLOCKED_CODES, true)) {
                        $fail('This coupon code is blocked.');
                    }
                },
            ],
            'type' => 'required|string|in:percentage,flat',
            'value' => [
                'required',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) use ($deactivating) {
                    if (!$deactivating && $this->input('type') === 'percentage' && $value > 90) {
                        $fail('Percentage coupon cannot exceed 90%.');
                    }
                },
            ],
            'valid_from' => 'required|date',
            'valid_until' => 'required|date|after:valid_from',
            'usage_limit' => $deactivating ? 'nullable|integer|min:1' : 'required|integer|min:1',
            'per_user_limit' => 'nullable|integer|min:1',
            'min_amount' => 'nullable|numeric|min:0',
            'max_amount' => 'nullable|numeric|min:0',
            'is_active' => 'required|boolean',
            'associations' => 'nullable|array',
            'associations.*.item_id' => 'required_with:associations|integer',
            'associations.*.item_type' => 'required_with:associations|in:user,package,service,plan,product',
        ];
    }
}
