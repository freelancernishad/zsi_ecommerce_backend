<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Models\Tax;
use Illuminate\Http\Request;

class TaxController extends Controller
{
    public function index()
    {
        return response()->json(['status' => 'success', 'data' => Tax::all()]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'country' => 'required|string',
            'state' => 'required|string',
            'tax_rate' => 'required|numeric|min:0|max:100',
        ]);

        $tax = Tax::updateOrCreate(
            ['country' => $request->country, 'state' => $request->state],
            ['tax_rate' => $request->tax_rate]
        );

        return response()->json(['status' => 'success', 'data' => $tax]);
    }

    public function show($id)
    {
        return response()->json(['status' => 'success', 'data' => Tax::findOrFail($id)]);
    }

    public function update(Request $request, $id)
    {
        $tax = Tax::findOrFail($id);

        $validated = $request->validate([
            'country' => 'sometimes|string',
            'state' => 'sometimes|string',
            'tax_rate' => 'sometimes|numeric|min:0|max:100',
        ]);

        $country = $validated['country'] ?? $tax->country;
        $state = $validated['state'] ?? $tax->state;
        $duplicate = Tax::where('country', $country)
            ->where('state', $state)
            ->where('id', '!=', $tax->id)
            ->exists();
        if ($duplicate) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'state' => ['A tax rate already exists for this country and state.'],
            ]);
        }

        $tax->update($validated);

        return response()->json(['status' => 'success', 'data' => $tax]);
    }

    public function destroy($id)
    {
        Tax::findOrFail($id)->delete();
        return response()->json(['status' => 'success', 'message' => 'Tax rate deleted successfully']);
    }
}
