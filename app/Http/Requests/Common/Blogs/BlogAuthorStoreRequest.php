<?php

namespace App\Http\Requests\Common\Blogs;

use Illuminate\Foundation\Http\FormRequest;

class BlogAuthorStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'role' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'avatar_url' => $this->hasFile('avatar_url')
                ? 'image|mimes:jpeg,png,jpg,webp,gif,avif|max:5120'
                : 'nullable|string|max:2048',
            'socials' => 'nullable|array',
            'socials.twitter' => 'nullable|string|max:2048',
            'socials.linkedin' => 'nullable|string|max:2048',
            'socials.facebook' => 'nullable|string|max:2048',
            'socials.instagram' => 'nullable|string|max:2048',
            'socials.website' => 'nullable|string|max:2048',
        ];
    }
}
