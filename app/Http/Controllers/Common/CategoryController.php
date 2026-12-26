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

        $category = Category::where('slug', $slug)
            ->where('status', 'active')
            ->with($relations)
            ->firstOrFail();

        if (!$request->boolean('lite')) {
            $products = $category->products()
                ->where('status', 'published')
                ->with('images')
                ->orderBy('id')
                ->paginate(max(1, min(100, $request->integer('per_page', 50))));
            $category->setRelation('products', $products->getCollection());
            $category->setAttribute('products_pagination', [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $category
        ]);
    }
}
