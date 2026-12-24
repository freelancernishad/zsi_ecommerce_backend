<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Models\UserActivity;
use Illuminate\Http\Request;

class ActivityController extends Controller
{
    public function track(Request $request)
    {
        $validated = $request->validate([
            'activity_type' => 'required|string|in:view,view_product,search,click,add_to_cart,wishlist,category_view,view_category',
            'entity_id' => 'nullable|integer|min:1',
            'entity_type' => 'nullable|string|max:50',
            'metadata' => 'nullable|array',
            'metadata.keyword' => 'nullable|string|max:100',
            'metadata.keywords' => 'nullable|array|max:10',
            'metadata.keywords.*' => 'nullable|string|max:100',
            'metadata.tags' => 'nullable|array|max:10',
            'metadata.tags.*' => 'nullable|string|max:50',
            'session_id' => 'nullable|string|max:120',
        ]);

        UserActivity::create([
            'user_id' => auth('user')->id(),
            'session_id' => $validated['session_id'] ?? null,
            'activity_type' => $validated['activity_type'],
            'entity_id' => $validated['entity_id'] ?? null,
            'entity_type' => $validated['entity_type'] ?? null,
            // Only whitelisted metadata keys are stored (bounded size).
            'metadata' => array_intersect_key($validated['metadata'] ?? [], array_flip(['keyword', 'keywords', 'tags'])) ?: null,
        ]);

        return response()->json(['status' => 'success']);
    }
}
