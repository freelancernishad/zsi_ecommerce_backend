<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function index()
    {
        $categories = Category::where('status', 'active')
            ->whereNull('parent_id')
            ->with(['children' => function ($query) {
                $query->where('status', 'active')
                    ->orderBy('home_order', 'asc')
                    ->orderBy('created_at', 'desc')
                    ->with(['children' => function ($subQuery) {
                        $subQuery->where('status', 'active')
                            ->orderBy('home_order', 'asc')
                            ->orderBy('created_at', 'desc');
                    }]);
            }])
            ->orderBy('home_order', 'asc')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $categories
        ]);
    }

    public function show(Request $request, $slug)
    {
        $relations = [
            'parent:id,name,slug,parent_id',
            'parent.parent:id,name,slug,parent_id',
            'parent.parent.parent:id,name,slug,parent_id',
            'children' => function ($query) {
                $query->where('status', 'active')
                    ->orderBy('home_order', 'asc')
                    ->orderBy('created_at', 'desc');
            },
        ];

        if (!$request->boolean('lite')) {
            $relations['products'] = function ($query) {
                $query->where('status', 'published')->with('images');
            };
        }

        $category = Category::where('slug', $slug)
            ->with($relations)
            ->firstOrFail();

        return response()->json([
            'status' => 'success',
            'data' => $category
        ]);
    }
}
