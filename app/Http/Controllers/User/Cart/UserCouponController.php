<?php

namespace App\Http\Controllers\User\Cart;

use App\Http\Controllers\Controller;
use App\Models\Coupon\Coupon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class UserCouponController extends Controller
{
    /**
     * Validate a coupon code and return discount details.
     */
    public function validateCoupon(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'coupon_code' => 'required|string',
            'product_amount' => 'required|numeric|min:0',
            'product_ids' => 'nullable|array',
            'product_ids.*' => 'integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'isError' => true,
                'Message' => 'Please enter a valid promo code.',
                'errors' => $validator->errors()
            ], 422);
        }

        $code = trim((string) $request->coupon_code);
        $coupon = Coupon::where('code', $code)->first();

        if (!$coupon) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code is not valid.'
            ], 400);
        }

        if (!$coupon->is_active) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code is no longer valid.'
            ], 400);
        }

        $now = now();
        if ($coupon->valid_from && $coupon->valid_from->gt($now)) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code is not active yet.'
            ], 400);
        }

        if ($coupon->valid_until && $coupon->valid_until->lt($now)) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code has expired.'
            ], 400);
        }

        // Check usage limit
        if ($coupon->hasUsageLimit()) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code has reached its redemption limit.'
            ], 400);
        }

        $productAmount = (float) $request->product_amount;

        // Check Minimum Amount
        if ($coupon->min_amount && $productAmount < $coupon->min_amount) {
            return response()->json([
                'isError' => true,
                'Message' => 'Minimum order of $' . number_format($coupon->min_amount, 2) . ' is required to use this promo code.'
            ], 400);
        }

        // Check User Associations (Specific Users)
        $userAssociations = $coupon->associations()->where('item_type', 'user')->get();
        if ($userAssociations->count() > 0) {
            try {
                $userId = auth('api')->id() ?? auth()->id();
            } catch (\Throwable $e) {
                $userId = null;
            }

            if (!$userId) {
                return response()->json([
                    'isError' => true,
                    'Message' => 'Please sign in to use this promo code.'
                ], 403);
            }

            if (!$userAssociations->contains('item_id', $userId)) {
                return response()->json([
                    'isError' => true,
                    'Message' => 'This promo code is not valid for your account.'
                ], 403);
            }
        }

        // Check Product Associations (Specific Products)
        $productAssociations = $coupon->associations()->where('item_type', 'product')->get();
        if ($productAssociations->count() > 0) {
            $cartProductIds = $request->product_ids ?? [];
            $matchingProducts = $productAssociations->whereIn('item_id', $cartProductIds);
            
            if ($matchingProducts->count() === 0) {
                return response()->json([
                    'isError' => true,
                    'Message' => 'This promo code cannot be applied to the items in your cart.'
                ], 400);
            }
        }

        // Calculate discount
        $discountAmount = $coupon->getDiscountAmount($productAmount);
        $finalAmount = max(0, $productAmount - $discountAmount);

        return response()->json([
            'isError' => false,
            'Message' => 'Promo code applied.',
            'data' => [
                'id' => $coupon->id,
                'code' => $coupon->code,
                'type' => $coupon->type,
                'value' => $coupon->value,
                'discount_amount' => round($discountAmount, 2),
                'final_amount' => round($finalAmount, 2),
                'original_amount' => $productAmount,
            ]
        ], 200);
    }
}
