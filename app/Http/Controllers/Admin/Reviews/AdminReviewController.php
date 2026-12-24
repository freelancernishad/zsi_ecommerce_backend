<?php

namespace App\Http\Controllers\Admin\Reviews;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\Request;

class AdminReviewController extends Controller
{
    /**
     * Admin UI speaks active/pending/rejected; the DB enum is active/inactive
     * (public reviews query only shows 'active'). Map at this boundary (M18) —
     * no migration, moderation = inactive = hidden from the storefront.
     */
    private const STATUS_TO_DB = [
        'active' => 'active',
        'pending' => 'pending',
        'rejected' => 'rejected',
        'inactive' => 'pending',
    ];

    private function presentReview(Review $review): Review
    {
        if ($review->status === 'inactive') {
            $review->status = 'pending';
        }
        return $review;
    }

    public function index(Request $request)
    {
        $query = Review::with(['user:id,name,email', 'product:id,name,slug'])->latest();

        if ($request->filled('status') && $request->status !== 'all') {
            $dbStatus = self::STATUS_TO_DB[$request->status] ?? null;
            if ($dbStatus === null) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid status filter.',
                ], 422);
            }
            if ($dbStatus === 'pending') $query->whereIn('status', ['pending', 'inactive']);
            else $query->where('status', $dbStatus);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('comment', 'like', "%{$search}%")
                  ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('user', fn ($u) => $u->where('email', 'like', "%{$search}%"));
            });
        }

        $reviews = $query->paginate(min(max((int) $request->get('per_page', 20), 1), 100));
        $reviews->getCollection()->transform(fn ($r) => $this->presentReview($r));

        return response()->json([
            'status' => 'success',
            'data' => $reviews,
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:active,pending,rejected,inactive',
        ]);

        $review = Review::findOrFail($id);
        $review->update(['status' => self::STATUS_TO_DB[$validated['status']]]);
        $review->product?->recalculateRatingStats();

        return response()->json(['status' => 'success', 'data' => $this->presentReview($review->fresh())]);
    }

    public function destroy($id)
    {
        $review = Review::findOrFail($id); $product = $review->product; $review->delete(); $product?->recalculateRatingStats();
        return response()->json(['status' => 'success', 'message' => 'Review deleted.']);
    }
}
