<?php

namespace App\Http\Controllers\User\Wishlist;

use App\Http\Controllers\Controller;
use App\Models\Wishlist;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WishlistController extends Controller
{
    /**
     * Display a listing of the user's wishlist items.
     */
    public function index()
    {
        $wishlist = Wishlist::where('user_id', Auth::id())
            ->whereHas('product', fn ($q) => $q->where('status', 'published'))
            ->with(['product.images', 'product.category.parent.parent.parent'])
            ->latest()
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $wishlist
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'product_id' => [
                'required',
                // L13: only published products can be wishlisted.
                \Illuminate\Validation\Rule::exists('products', 'id')->where('status', 'published'),
            ],
        ]);

        $wishlist = Wishlist::updateOrCreate([
            'user_id' => Auth::id(),
            'product_id' => $request->product_id
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Product added to wishlist',
            'data' => $wishlist
        ], 201);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $wishlist = Wishlist::where('user_id', Auth::id())
            ->where('id', $id)
            ->firstOrFail();

        $wishlist->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Product removed from wishlist'
        ]);
    }
}
