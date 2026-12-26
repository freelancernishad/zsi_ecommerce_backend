<?php

namespace App\Http\Controllers\Common\Blogs\BlogPost;

use App\Models\Blog\BlogPost as Article;
use App\Models\Blog\BlogCategory as Category;
use App\Services\FileSystem\FileUploadService;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\Common\Blogs\BlogPostStoreRequest;

class BlogPostController extends Controller
{
    private const PUBLIC_LIMIT = 200;

    public function __construct(protected FileUploadService $fileUploadService)
    {
    }

    public function uploadImage(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpeg,png,jpg,webp,gif,avif|max:5120',
            'folder' => 'nullable|in:banners,authors',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first('image') ?: 'Invalid image file.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $folder = $request->input('folder') === 'authors' ? 'blogs/authors' : 'blogs/banners';

        try {
            $url = $this->fileUploadService->uploadFileToS3($request->file('image'), $folder);

            return response()->json([
                'success' => true,
                'message' => 'Image uploaded successfully',
                'data' => ['url' => $url],
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => \App\Support\PublicError::text($e, 'The image could not be uploaded.'),
            ], 500);
        }
    }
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

    /** Visitors get at most PUBLIC_LIMIT articles a request; ?page= gives the older ones. */
    private function limited($query, Request $request)
    {
        $wanted = (int) $request->input('limit');
        $limit = $wanted > 0 ? min($wanted, self::PUBLIC_LIMIT) : self::PUBLIC_LIMIT;

        return $query->forPage(max(1, min(10000, (int) $request->input('page', 1))), $limit);
    }

    /**
     * Display a listing of the articles.
     */
    public function index(Request $request)
    {
        if ($request->is('api/admin/*')) {
            $articles = Article::with(['categories', 'author'])
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'message' => 'Articles retrieved successfully',
                'data' => $articles,
            ], 200);
        }

        $query = Article::with(['categories', 'author'])->live();

        if ($request->filled('category')) {
            $categorySlug = (string) $request->input('category');
            $query->whereHas('categories', function ($q) use ($categorySlug) {
                $q->where('slug', $categorySlug);
            });
        }

        if ($request->filled('tag')) {
            $tag = trim((string) $request->input('tag'));
            $query->where('tags', 'like', '%' . $tag . '%');
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%' . $search . '%')
                    ->orWhere('excerpt', 'like', '%' . $search . '%')
                    ->orWhere('tags', 'like', '%' . $search . '%');
            });
        }

        if ($request->input('sort') === 'popular') {
            $query->orderByDesc('views')->orderByDesc('id');
        } else {
            $query->orderByDesc('published_at')->orderByDesc('id');
        }

        $articles = $this->limited($query, $request)->get();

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

        $bannerImage = $request->input('banner_image');
        if ($request->hasFile('banner_image')) {
            $bannerImage = $this->fileUploadService->uploadFileToS3($request->file('banner_image'), 'blogs/banners');
        }

        $article = Article::create([
            'title' => $request->input('title'),
            'slug' => $slug,
            'excerpt' => $request->input('excerpt'),
            'content' => \App\Services\HtmlSanitizer::clean($request->input('content') ?? ''),
            'banner_image' => $bannerImage,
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
     * Display the specified published article by slug with related articles.
     */
    public function showBySlug(Request $request, string $slug)
    {
        $article = Article::with(['categories', 'author'])
            ->where('slug', $slug)
            ->live()
            ->first();

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        if (!$request->boolean('skip_view')) {
            $article->increment('views');
            $article->refresh();
            $article->load(['categories', 'author']);
        }

        $categoryIds = $article->categories->pluck('id')->all();

        $related = collect();
        if (!empty($categoryIds)) {
            $related = Article::with(['categories', 'author'])
                ->live()
                ->where('id', '!=', $article->id)
                ->whereHas('categories', function ($q) use ($categoryIds) {
                    $q->whereIn('blog_categories.id', $categoryIds);
                })
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->limit(3)
                ->get();
        }

        if ($related->count() < 3) {
            $excludeIds = $related->pluck('id')->push($article->id)->all();
            $more = Article::with(['categories', 'author'])
                ->live()
                ->whereNotIn('id', $excludeIds)
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->limit(3 - $related->count())
                ->get();
            $related = $related->merge($more);
        }

        return response()->json([
            'message' => 'Article retrieved successfully',
            'data' => $article,
            'article' => $article,
            'related_articles' => $related->values(),
        ], 200);
    }

    /**
     * Display the specified article with its categories.
     */
    public function show(Request $request, $id)
    {
        $query = Article::with(['categories', 'author'])
            ->when(!$request->is('api/admin/*'), fn ($q) => $q->live());
        $article = is_numeric($id)
            ? $query->find($id)
            : $query->where('slug', $id)->first();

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

        $bannerImage = $request->input('banner_image');
        if ($request->hasFile('banner_image')) {
            $bannerImage = $this->fileUploadService->uploadFileToS3($request->file('banner_image'), 'blogs/banners');
        }

        $article->update([
            'title' => $request->input('title'),
            'slug' => $slug,
            'excerpt' => $request->input('excerpt'),
            'content' => \App\Services\HtmlSanitizer::clean($request->input('content') ?? ''),
            'banner_image' => $bannerImage,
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
            })->when(!$request->is('api/admin/*'), fn ($q) => $this->limited($q->live()->orderByDesc('published_at')->orderByDesc('id'), $request))->get();

            return response()->json(['message' => 'Articles retrieved successfully', 'data' => $articles], 200);
        }

        if ($categorySlug) {
            $category = Category::with('children')->where('slug', $categorySlug)->first();

            if (!$category) {
                return response()->json(['message' => 'Category not found'], 404);
            }

            $articles = Article::with(['categories', 'author'])->whereHas('categories', function ($query) use ($category) {
                $query->whereIn('blog_categories.id', $category->descendantsAndSelf()->pluck('id'));
            })->when(!$request->is('api/admin/*'), fn ($q) => $this->limited($q->live()->orderByDesc('published_at')->orderByDesc('id'), $request))->get();

            return response()->json(['message' => 'Articles retrieved successfully', 'data' => $articles], 200);
        }
    }
}
