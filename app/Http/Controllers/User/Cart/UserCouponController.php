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
            'coupon_code' => 'required|string|max:64',
            'product_amount' => 'required|numeric|min:0|max:100000000',
            'product_ids' => 'nullable|array|max:100',
            'product_ids.*' => 'integer',
            'items' => 'nullable|array|max:100',
            'items.*.product_id' => 'required_with:items|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.quantity' => 'required_with:items|integer|min:1|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'isError' => true,
                'Message' => 'Please enter a valid promo code.',
                'errors' => $validator->errors()
            ], 422);
        }

        $coupon = Coupon::findByCode($request->coupon_code);

        if (!$coupon) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code is not valid.'
            ], 400);
        }

        // Same gate as checkout: inactive, blocked legacy codes
        // (SIHABTEST/TEST94/MAX95), >90% and out-of-window coupons must
        // never preview as applied only to fail at place-order.
        if (!$coupon->isValid()) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code is not valid.'
            ], 400);
        }

        // Check usage limit
        if ($coupon->hasUsageLimit()) {
            return response()->json([
                'isError' => true,
                'Message' => 'This promo code has reached its redemption limit.'
            ], 400);
        }

        // Per-user limit (null = unlimited, previous behaviour)
        if ($coupon->per_user_limit) {
            try {
                $limitUserId = auth('api')->id() ?? auth()->id();
            } catch (\Throwable $e) {
                $limitUserId = null;
            }
            if (!$limitUserId) {
                return response()->json([
                    'isError' => true,
                    'Message' => 'Please sign in to use this promo code.'
                ], 403);
            }
            if ($coupon->hasPerUserLimitReached((int) $limitUserId)) {
                return response()->json([
                    'isError' => true,
                    'Message' => 'You have already used this promo code the maximum number of times.'
                ], 400);
            }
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

        // H2: for product-restricted coupons the discount base is the
        // eligible items' subtotal, computed from server prices.
        $discountBase = $productAmount;
        if ($request->filled('items')) {
            $eligibleIds = $productAssociations->count() > 0
                ? $productAssociations->pluck('item_id')->map(fn ($v) => (int) $v)->all()
                : null; // unrestricted: every line is eligible, priced server-side
            $discountBase = 0.0;
            foreach ((array) $request->input('items') as $line) {
                $pid = (int) ($line['product_id'] ?? 0);
                if ($eligibleIds !== null && !in_array($pid, $eligibleIds, true)) {
                    continue;
                }
                $qty = max(1, (int) ($line['quantity'] ?? 1));
                $unit = 0.0;
                if (!empty($line['variant_id'])) {
                    $variant = \App\Models\ProductVariant::where('id', (int) $line['variant_id'])
                        ->where('product_id', $pid)->first();
                    if ($variant) {
                        $unit = (float) (($variant->discount_price ?? 0) > 0 ? $variant->discount_price : $variant->price);
                    }
                }
                if ($unit <= 0) {
                    $product = \App\Models\Product::find($pid);
                    if ($product) {
                        $unit = (float) (($product->sale_price ?? 0) > 0 ? $product->sale_price : $product->price);
                    }
                }
                $discountBase += $unit * $qty;
            }
            $discountBase = round($discountBase, 2);
        }

        if ($coupon->min_amount && $discountBase < (float) $coupon->min_amount) {
            return response()->json([
                'isError' => true,
                'Message' => 'Minimum order of $' . number_format($coupon->min_amount, 2) . ' is required to use this promo code.'
            ], 400);
        }

        // Calculate discount
        $discountAmount = $coupon->getDiscountAmount($discountBase);
        $finalAmount = max(0, $discountBase - $discountAmount);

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
                'original_amount' => round($discountBase, 2),
            ]
        ], 200);
    }
}
