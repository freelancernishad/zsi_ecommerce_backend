<?php

namespace App\Http\Controllers\Admin\Categories;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 20);
        $parentId = $request->get('parent_id');
        $showOnHome = $request->get('show_on_home');
        
        $query = Category::select('id', 'name', 'slug', 'image', 'status', 'created_at', 'show_on_home', 'home_order');
        
        if ($showOnHome !== null) {
            $query->where('show_on_home', (int) $showOnHome);
        }
        
        if ($parentId) {
            $query->where('parent_id', $parentId);
            $categories = $query->get(); // No pagination for dependent dropdowns
            
            return response()->json([
                'status' => 'success', 
                'Message' => 'Success',
                'data' => $categories
            ]);
        }
        
        $categories = $query->whereNull('parent_id')
            ->with(['children' => function($query) {
                $query->select('id', 'parent_id')->with(['children' => function($q) {
                    $q->select('id', 'parent_id');
                }]);
            }])
            ->withCount('children')
            ->orderBy('home_order', 'asc')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        // Map categories to include recursive products_count and total_sales
        $categories->getCollection()->transform(function($category) {
            // Collect all descendant IDs
            $allCategoryIds = [$category->id];
            foreach ($category->children as $child) {
                $allCategoryIds[] = $child->id;
                foreach ($child->children as $grandchild) {
                    $allCategoryIds[] = $grandchild->id;
                }
            }

            // Recursive Product Count
            $category->products_count = \App\Models\Product::where(function ($q) use ($allCategoryIds) {
                $q->whereIn('category_id', $allCategoryIds)
                  ->orWhereHas('categories', function ($sq) use ($allCategoryIds) {
                      $sq->whereIn('categories.id', $allCategoryIds);
                  });
            })->count();

            // Recursive Total Sales
            $totalSale = \Illuminate\Support\Facades\DB::table('order_items')
                ->join('products', 'order_items.product_id', '=', 'products.id')
                ->where(function ($q) use ($allCategoryIds) {
                    $q->whereIn('products.category_id', $allCategoryIds)
                      ->orWhereExists(function ($sq) use ($allCategoryIds) {
                          $sq->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from('category_product')
                            ->whereColumn('category_product.product_id', 'products.id')
                            ->whereIn('category_product.category_id', $allCategoryIds);
                      });
                })
                ->sum(\Illuminate\Support\Facades\DB::raw('order_items.quantity * order_items.price'));
            
            $category->total_sales = $totalSale ?: 0;
            
            // Clean up children from the collection to keep response light
            unset($category->children);
            return $category;
        });
            
        return response()->json([
            'status' => 'success', 
            'Message' => 'Success',
            'data' => $categories
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'parent_id' => 'nullable|integer|exists:categories,id',
            'home_order' => 'nullable|integer|min:0',
            'status' => 'required|in:active,inactive',
            'show_on_home' => 'nullable|boolean',
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $fileUploadService = app(\App\Services\FileSystem\FileUploadService::class);
            $imagePath = $fileUploadService->uploadFileToS3($request->file('image'), 'categories/images');
        } elseif (is_string($request->image)) {
            $imagePath = $request->image;
        }

        $category = Category::create([
            'name' => $request->name,
            'slug' => $this->generateUniqueSlug($request->name, $request->parent_id),
            'description' => $request->description,
            'image' => $imagePath,
            'parent_id' => $request->parent_id,
            'status' => $request->status,
            'show_on_home' => $request->show_on_home ?? false,
            'home_order' => $request->home_order ?? 0,
        ]);

        app(\App\Services\FrontendRevalidateService::class)->revalidate('categories');
        return response()->json(['status' => 'success', 'data' => $category]);
    }

    public function show($idOrSlug)
    {
        $query = Category::with(['children' => function($query) {
            $query->withCount('allProducts as products_count')->with(['children' => function($q) {
                $q->withCount('allProducts as products_count');
            }]);
        }]);

        if (is_numeric($idOrSlug)) {
            $category = $query->where('id', $idOrSlug)->firstOrFail();
        } else {
            $category = $query->where('slug', $idOrSlug)->firstOrFail();
        }
            
        return response()->json(['status' => 'success', 'data' => $category]);
    }

    public function tree()
    {
        // Fetch top-level categories with recursive children
        $categories = Category::whereNull('parent_id')
            ->with(['children' => function($query) {
                $query->with(['children']);
            }])
            ->get();

        return response()->json(['status' => 'success', 'data' => $categories]);
    }

    public function update(Request $request, $id)
    {
        $category = Category::findOrFail($id);
        
        $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'parent_id' => 'nullable|exists:categories,id',
            'status' => 'sometimes|required|in:active,inactive',
            'show_on_home' => 'sometimes|nullable|boolean',
            'home_order' => 'sometimes|nullable|integer',
        ]);

        if ($request->has('name')) {
            $category->slug = $this->generateUniqueSlug($request->name, $request->get('parent_id', $category->parent_id), $category->id);
        }

        $category->update($request->only(['name', 'description', 'image', 'parent_id', 'status', 'show_on_home', 'home_order']));

        app(\App\Services\FrontendRevalidateService::class)->revalidate('categories');
        return response()->json([
            'status'      => 'success',
            'Message'     => 'Success',
            'isError'     => false,
            'data'        => $category,
        ]);
    }

    public function reorder(Request $request)
    {
        $request->validate([
            'items'             => 'required|array',
            'items.*.id'        => 'required|integer|exists:categories,id',
            'items.*.home_order'=> 'required|integer|min:0',
        ]);

        \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
            foreach ($request->items as $item) {
                Category::where('id', $item['id'])
                    ->update(['home_order' => $item['home_order']]);
            }
        });

        app(\App\Services\FrontendRevalidateService::class)->revalidate('categories');
        return response()->json([
            'status'  => 'success',
            'Message' => 'Success',
            'isError' => false,
        ]);
    }

    public function destroy($id)
    {
        $category = Category::findOrFail($id);

        \Illuminate\Support\Facades\DB::transaction(function () use ($category) {
            // 1. Get all descendant IDs
            $descendantIds = $this->getAllDescendantIds($category->id);
            $allIds = array_merge([$category->id], $descendantIds);

            // 2. Set category references to null in products
            \App\Models\Product::whereIn('category_id', $allIds)->update(['category_id' => null]);
            \App\Models\Product::whereIn('sub_category_id', $allIds)->update(['sub_category_id' => null]);
            \App\Models\Product::whereIn('sub_sub_category_id', $allIds)->update(['sub_sub_category_id' => null]);

            // Clean up pivot table associations
            \Illuminate\Support\Facades\DB::table('category_product')->whereIn('category_id', $allIds)->delete();

            // 3. Delete categories
            Category::whereIn('id', $allIds)->delete();
        });

        app(\App\Services\FrontendRevalidateService::class)->revalidate('categories');
        return response()->json(['status' => 'success', 'message' => 'Category and its subcategories deleted successfully']);
    }

    private function getAllDescendantIds($parentId)
    {
        $ids = [];
        $childrenIds = Category::where('parent_id', $parentId)->pluck('id')->toArray();
        foreach ($childrenIds as $childId) {
            $ids[] = (int) $childId;
            $ids = array_merge($ids, $this->getAllDescendantIds($childId));
        }
        return $ids;
    }

    private function generateUniqueSlug($name, $parentId = null, $ignoreId = null)
    {
        $slug = Str::slug($name);
        
        $query = Category::where('slug', $slug);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }
        
        if ($query->exists() && $parentId) {
            $parent = Category::find($parentId);
            if ($parent) {
                $slug = Str::slug($parent->name . ' ' . $name);
            }
        }
        
        $originalSlug = $slug;
        $count = 1;

        while (true) {
            $query = Category::where('slug', $slug);
            if ($ignoreId) {
                $query->where('id', '!=', $ignoreId);
            }
            if (!$query->exists()) {
                break;
            }
            $slug = $originalSlug . '-' . $count;
            $count++;
        }

        return $slug;
    }
}
