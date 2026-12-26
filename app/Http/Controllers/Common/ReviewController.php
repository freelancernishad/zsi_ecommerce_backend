<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Services\FileSystem\FileUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class ReviewController extends Controller
{
    protected $fileUploadService;

    public function __construct(FileUploadService $fileUploadService)
    {
        $this->fileUploadService = $fileUploadService;
    }

    public function index()
    {
        $reviews = Review::where('user_id', Auth::id())
            ->with(['product.images'])
            ->latest()
            ->limit(200)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $reviews
        ]);
    }

    /** Without ?page the newest reviews as a plain list, with ?page a paginator. */
    public function productReviews(Request $request, $productId)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 50)));
        $query = Review::where('product_id', $productId)
            ->where('status', 'active')
            ->with(['user:id,name'])
            ->latest()
            ->latest('id');
        $reviews = $request->has('page') ? $query->paginate($perPage) : $query->limit($perPage)->get();

        return response()->json([
            'status' => 'success',
            'data' => $reviews,
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
            'images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        // Prevent duplicate reviews for the same product (#41)
        $alreadyReviewed = Review::where('user_id', Auth::id())
            ->where('product_id', $request->product_id)
            ->exists();
        if ($alreadyReviewed) {
            return response()->json([
                'status' => 'error',
                'message' => 'You have already reviewed this product.',
            ], 422);
        }

        // Verified purchase check: only delivered orders (#41)
        $hasPurchased = \App\Models\OrderItem::where('product_id', $request->product_id)
            ->whereHas('order', function ($query) {
                $query->where('user_id', Auth::id())->whereIn('status', ['delivered', 'completed']);
            })
            ->exists();
        if (!$hasPurchased) {
            return response()->json([
                'status' => 'error',
                'message' => 'You can only review products from your delivered orders.',
            ], 422);
        }

        try {
            $imageUrls = [];
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $image) {
                    $imageUrls[] = $this->fileUploadService->uploadFileToS3($image, 'reviews');
                }
            }

            $review = Review::create([
                'user_id' => Auth::id(),
                'product_id' => $request->product_id,
                'rating' => $request->rating,
                'comment' => $request->comment ? trim(strip_tags($request->comment)) : null,
                'images' => $imageUrls,
                'status' => 'pending', // Moderation first: admin approves before it shows publicly
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Review submitted successfully and is awaiting approval.',
                'data' => $review->load('user')
            ], 201);

        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json(['status' => 'error', 'message' => 'You have already reviewed this product.'], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to submit review. Please try again.'
            ], 500);
        }
    }

    public function pendingReviews()
    {
        $userId = Auth::id();
        
        // Find which products have already been reviewed by this user
        $reviewedProductIds = Review::where('user_id', $userId)
            ->pluck('product_id')
            ->toArray();

        // Find all OrderItems in DELIVERED orders for this user that haven't been reviewed
        $pendingOrderItems = \App\Models\OrderItem::whereHas('order', function ($query) use ($userId) {
            $query->where('user_id', $userId)
                  ->whereIn('status', ['delivered', 'completed']);
        })
        ->whereNotIn('product_id', $reviewedProductIds)
        ->with(['product.images', 'variant'])
        ->get();

        return response()->json([
            'status' => 'success',
            'data' => $pendingOrderItems
        ]);
    }
}
