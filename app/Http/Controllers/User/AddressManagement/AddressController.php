<?php

namespace App\Http\Controllers\User\AddressManagement;

use App\Http\Controllers\Controller;
use App\Models\Address;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AddressController extends Controller
{
    public function index()
    {
        $addresses = Address::where('user_id', Auth::id())->get();
        return response()->json(['status' => 'success', 'data' => $addresses]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'required|string|max:50',
            'street_address' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'state' => 'nullable|string|max:255',
            'zip_code' => 'required|string|max:50',
            'country' => 'required|string|max:255',
            'type' => 'nullable|string|max:50',
            'is_default' => 'nullable|boolean',
        ]);

        $validated['last_name'] = $validated['last_name'] ?? '';
        if (!empty($validated['is_default'])) {
            Address::where('user_id', Auth::id())->update(['is_default' => false]);
        }
        $address = Address::create(array_merge($validated, [
            'user_id' => Auth::id(),
        ]));

        return response()->json(['status' => 'success', 'data' => $address]);
    }

    public function update(Request $request, $id)
    {
        $address = Address::where('user_id', Auth::id())->findOrFail($id);

        $validated = $request->validate([
            'first_name' => 'sometimes|required|string|max:255',
            'last_name' => 'sometimes|nullable|string|max:255',
            'email' => 'sometimes|required|email|max:255',
            'phone' => 'sometimes|required|string|max:50',
            'street_address' => 'sometimes|required|string|max:255',
            'city' => 'sometimes|required|string|max:255',
            'state' => 'nullable|string|max:255',
            'zip_code' => 'sometimes|required|string|max:50',
            'country' => 'sometimes|required|string|max:255',
            'type' => 'nullable|string|max:50',
            'is_default' => 'nullable|boolean',
        ]);

        if (!empty($validated['is_default'])) {
            Address::where('user_id', Auth::id())
                ->where('id', '!=', $address->id)
                ->update(['is_default' => false]);
        }

        if (array_key_exists('last_name', $validated)) $validated['last_name'] = $validated['last_name'] ?? '';
        $address->update($validated);

        return response()->json(['status' => 'success', 'data' => $address]);
    }

    public function destroy($id)
    {
        Address::where('user_id', Auth::id())->findOrFail($id)->delete();
        return response()->json(['status' => 'success', 'message' => 'Address deleted']);
    }
}
