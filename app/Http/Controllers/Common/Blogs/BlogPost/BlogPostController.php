<?php

namespace App\Http\Controllers\Common\Blogs\BlogPost;

use App\Models\Blog\BlogPost as Article;
use App\Models\Blog\BlogCategory as Category;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\Common\Blogs\BlogPostStoreRequest;

class BlogPostController extends Controller
{
    private function generateUniqueSlug(string $base, ?int $ignoreId = null): string
    {
        $slug = Str::slug($base);
        if ($slug === '') {
            $slug = 'post';
        }

        $original = $slug;
        $counter = 2;

        while (
            Article::where('slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $original . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Display a listing of the articles.
     */
    public function index(Request $request)
    {
        $isAdmin = $request->is('api/admin/*') || $request->boolean('full');

        $articles = Article::with(['categories', 'author'])
            ->orderByDesc('id')
            ->get()
            ->map(function ($article) use ($isAdmin) {
                if (!$isAdmin) {
                    $article->content = Str::limit(strip_tags((string) $article->content), 100);
                }
                return $article;
            });

        return response()->json([
            'message' => 'Articles retrieved successfully',
            'data' => $articles,
        ], 200);
    }

    /**
     * Store a newly created article in storage.
     */
    public function store(BlogPostStoreRequest $request)
    {
        $slugSource = $request->input('slug') ?: $request->input('title');
        $slug = $this->generateUniqueSlug((string) $slugSource);

        $article = Article::create([
            'title' => $request->input('title'),
            'slug' => $slug,
            'excerpt' => $request->input('excerpt'),
            'content' => $request->input('content') ?? '',
            'banner_image' => $request->input('banner_image'),
            'author_id' => $request->input('author_id'),
            'status' => $request->input('status') ?? 'draft',
            'published_at' => $request->input('published_at'),
            'tags' => $request->input('tags'),
            'views' => $request->input('views') ?? 0,
            'focus_keyword' => $request->input('focus_keyword'),
            'meta_title' => $request->input('meta_title'),
            'meta_description' => $request->input('meta_description'),
            'canonical_url' => $request->input('canonical_url'),
        ]);

        if ($request->has('category_ids')) {
            $categoryIds = array_values(array_filter((array) $request->input('category_ids')));
            if (!empty($categoryIds)) {
                $article->categories()->sync($categoryIds);
            }
        } elseif ($request->filled('category_id')) {
            $article->categories()->sync([$request->input('category_id')]);
        }

        $article->load(['categories', 'author']);

        return response()->json([
            'message' => 'Article created successfully',
            'data' => $article,
            'article' => $article,
        ], 201);
    }

    /**
     * Display the specified article with its categories.
     */
    public function show($id)
    {
        $article = Article::with(['categories', 'author'])->find($id);

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        return response()->json([
            'message' => 'Article retrieved successfully',
            'data' => $article,
            'article' => $article,
        ], 200);
    }

    /**
     * Update the specified article in storage.
     */
    public function update(BlogPostStoreRequest $request, $id)
    {
        $article = Article::find($id);

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        $slugSource = $request->input('slug') ?: $article->slug;
        $slug = $this->generateUniqueSlug((string) $slugSource, (int) $article->id);

        $article->update([
            'title' => $request->input('title'),
            'slug' => $slug,
            'excerpt' => $request->input('excerpt'),
            'content' => $request->input('content') ?? '',
            'banner_image' => $request->input('banner_image'),
            'author_id' => $request->input('author_id'),
            'status' => $request->input('status') ?? $article->status,
            'published_at' => $request->input('published_at'),
            'tags' => $request->input('tags'),
            'views' => $request->has('views') ? ($request->input('views') ?? 0) : $article->views,
            'focus_keyword' => $request->input('focus_keyword'),
            'meta_title' => $request->input('meta_title'),
            'meta_description' => $request->input('meta_description'),
            'canonical_url' => $request->input('canonical_url'),
        ]);

        if ($request->has('category_ids')) {
            $categoryIds = array_values(array_filter((array) $request->input('category_ids')));
            $article->categories()->sync($categoryIds);
        } elseif ($request->has('category_id')) {
            $categoryId = $request->input('category_id');
            $article->categories()->sync($categoryId ? [$categoryId] : []);
        }

        $article->load(['categories', 'author']);

        return response()->json([
            'message' => 'Article updated successfully',
            'data' => $article,
            'article' => $article,
        ], 200);
    }

    /**
     * Remove the specified article from storage.
     */
    public function destroy($id)
    {
        $article = Article::find($id);

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        // Delete the article along with the categories association
        $article->categories()->detach();
        $article->delete();

        return response()->json(['message' => 'Article deleted successfully'], 200);
    }

    /**
     * Associate a category with the article.
     */
    public function addCategory(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'category_id' => 'required|exists:blog_categories,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 400);
        }

        $article = Article::find($id);

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        $article->categories()->attach($request->category_id);

        return response()->json(['message' => 'Category added to the article', 'article' => $article], 200);
    }

    /**
     * Remove a category from the article.
     */
    public function removeCategory(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'category_id' => 'required|exists:blog_categories,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 400);
        }

        $article = Article::find($id);

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        $article->categories()->detach($request->category_id);

        return response()->json(['message' => 'Category removed from the article', 'article' => $article], 200);
    }

    /**
     * Get articles by category id or slug (including child categories at all levels).
     */
    public function getArticlesByCategory(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'category_id' => 'nullable|exists:blog_categories,id',
            'slug' => 'nullable|exists:blog_categories,slug'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 400);
        }

        $categoryId = $request->input('category_id');
        $categorySlug = $request->input('slug');

        if (!$categoryId && !$categorySlug) {
            return response()->json(['message' => 'Category ID or Slug is required'], 400);
        }

        if ($categoryId) {
            $category = Category::with('children')->find($categoryId);

            if (!$category) {
                return response()->json(['message' => 'Category not found'], 404);
            }

            $articles = Article::with(['categories', 'author'])->whereHas('categories', function ($query) use ($category) {
                $query->whereIn('blog_categories.id', $category->descendantsAndSelf()->pluck('id'));
            })->get();

            return response()->json(['message' => 'Articles retrieved successfully', 'data' => $articles], 200);
        }

        if ($categorySlug) {
            $category = Category::with('children')->where('slug', $categorySlug)->first();

            if (!$category) {
                return response()->json(['message' => 'Category not found'], 404);
            }

            $articles = Article::with(['categories', 'author'])->whereHas('categories', function ($query) use ($category) {
                $query->whereIn('blog_categories.id', $category->descendantsAndSelf()->pluck('id'));
            })->get();

            return response()->json(['message' => 'Articles retrieved successfully', 'data' => $articles], 200);
        }
    }
}
