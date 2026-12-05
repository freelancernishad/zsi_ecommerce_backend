<?php

namespace App\Http\Requests\Common\Blogs;

use Illuminate\Foundation\Http\FormRequest;

class BlogPostStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'excerpt' => 'nullable|string',
            'content' => 'nullable|string',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:blog_categories,id',
            'category_id' => 'nullable|exists:blog_categories,id',
            'author_id' => 'nullable|exists:blog_authors,id',
            'banner_image' => $this->hasFile('banner_image')
                ? 'image|mimes:jpeg,png,jpg,webp,gif,avif|max:5120'
                : 'nullable|string|max:2048',
            'status' => 'nullable|in:draft,published,scheduled,archived',
            'published_at' => 'nullable|date',
            'tags' => 'nullable|string',
            'views' => 'nullable|integer|min:0',
            'focus_keyword' => 'nullable|string|max:255',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string',
            'canonical_url' => 'nullable|string|max:2048',
        ];
    }
}
