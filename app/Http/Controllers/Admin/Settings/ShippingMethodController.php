<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Models\ShippingMethod;
use Illuminate\Http\Request;

class ShippingMethodController extends Controller
{
    public function index()
    {
        return response()->json(['status' => 'success', 'data' => ShippingMethod::all()]);
    }

    public function store(Request $request)
    {
        $id = $request->id;
        $request->validate([
            'name' => 'required|string|unique:shipping_methods,name,' . $id,
            'cost' => 'required|numeric|min:0',
            'is_active' => 'boolean',
        ]);

        $method = ShippingMethod::updateOrCreate(
            ['id' => $id],
            $request->only(['name', 'cost', 'is_active'])
        );

        return response()->json(['status' => 'success', 'data' => $method]);
    }

    public function show($id)
    {
        return response()->json(['status' => 'success', 'data' => ShippingMethod::findOrFail($id)]);
    }

    public function update(Request $request, $id)
    {
        $method = ShippingMethod::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|string|unique:shipping_methods,name,' . $method->id,
            'cost' => 'sometimes|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $method->update($validated);

        return response()->json(['status' => 'success', 'data' => $method]);
    }

    public function destroy($id)
    {
        ShippingMethod::findOrFail($id)->delete();
        return response()->json([
            'status' => 'success', 
            'message' => 'Shipping method deleted successfully'
        ]);
    }
}
