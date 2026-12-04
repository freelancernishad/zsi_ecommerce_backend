<?php

namespace App\Http\Controllers\User\Management;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserPaymentMethod;
use App\Services\Gateways\StripeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class UserPaymentMethodController extends Controller
{
    public function index()
    {
        $userId = Auth::id();
        if ($userId) {
            app(StripeService::class)->deduplicateUserPaymentMethods((int) $userId);
        }
        $methods = UserPaymentMethod::where('user_id', $userId)->get();
        return response()->json(['status' => 'success', 'data' => $methods]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'type' => 'required|string',
            'last4' => 'required|string|size:4',
            'expiry_date' => 'required|string',
            'cardholder_name' => 'required|string',
            'is_default' => 'boolean'
        ]);

        $userId = Auth::id();
        $normalizedType = strtolower(trim((string) $request->type));

        $method = DB::transaction(function () use ($request, $userId, $normalizedType) {
            User::where('id', $userId)->lockForUpdate()->first();

            $existing = UserPaymentMethod::where('user_id', $userId)
                ->whereRaw('LOWER(type) = ?', [$normalizedType])
                ->where('last4', $request->last4)
                ->where('expiry_date', $request->expiry_date)
                ->first();

            if ($request->is_default) {
                UserPaymentMethod::where('user_id', $userId)->update(['is_default' => false]);
            }

            if ($existing) {
                $existing->update([
                    'type' => $request->type,
                    'cardholder_name' => $request->cardholder_name,
                    'is_default' => $request->has('is_default') ? (bool) $request->is_default : $existing->is_default,
                ]);
                return $existing;
            }

            $hasDefault = UserPaymentMethod::where('user_id', $userId)
                ->where('is_default', true)
                ->exists();

            return UserPaymentMethod::create([
                'user_id' => $userId,
                'type' => $request->type,
                'last4' => $request->last4,
                'expiry_date' => $request->expiry_date,
                'cardholder_name' => $request->cardholder_name,
                'is_default' => $request->has('is_default') ? (bool) $request->is_default : !$hasDefault,
            ]);
        });

        return response()->json(['status' => 'success', 'data' => $method]);
    }

    public function update(Request $request, $id)
    {
        $method = UserPaymentMethod::where('user_id', Auth::id())->findOrFail($id);

        if ($request->has('is_default') && $request->is_default) {
            UserPaymentMethod::where('user_id', Auth::id())->update(['is_default' => false]);
            $method->is_default = true;
        }

        $method->fill($request->only(['expiry_date', 'cardholder_name']));
        $method->save();

        return response()->json(['status' => 'success', 'data' => $method]);
    }

    public function destroy($id)
    {
        $method = UserPaymentMethod::where('user_id', Auth::id())->findOrFail($id);
        $method->delete();

        return response()->json(['status' => 'success', 'message' => 'Payment method deleted']);
    }
}
