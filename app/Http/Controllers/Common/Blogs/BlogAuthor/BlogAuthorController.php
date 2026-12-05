<?php

namespace App\Http\Controllers\Common\Blogs\BlogAuthor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Common\Blogs\BlogAuthorStoreRequest;
use App\Models\Blog\BlogAuthor;

class BlogAuthorController extends Controller
{
    private function normalizeSocials(?array $socials): array
    {
        $socials = $socials ?? [];
        return [
            'twitter' => (string) ($socials['twitter'] ?? ''),
            'linkedin' => (string) ($socials['linkedin'] ?? ''),
            'facebook' => (string) ($socials['facebook'] ?? ''),
            'instagram' => (string) ($socials['instagram'] ?? ''),
            'website' => (string) ($socials['website'] ?? ''),
        ];
    }

    public function index()
    {
        $authors = BlogAuthor::orderBy('id', 'asc')->get();

        return response()->json([
            'message' => 'Authors retrieved successfully',
            'data' => $authors,
        ], 200);
    }

    public function store(BlogAuthorStoreRequest $request)
    {
        $author = BlogAuthor::create([
            'name' => $request->input('name'),
            'role' => $request->input('role'),
            'description' => $request->input('description'),
            'avatar_url' => $request->input('avatar_url'),
            'socials' => $this->normalizeSocials($request->input('socials')),
        ]);

        return response()->json([
            'message' => 'Author created successfully',
            'data' => $author,
        ], 201);
    }

    public function show($id)
    {
        $author = BlogAuthor::find($id);

        if (!$author) {
            return response()->json(['message' => 'Author not found'], 404);
        }

        return response()->json([
            'message' => 'Author retrieved successfully',
            'data' => $author,
        ], 200);
    }

    public function update(BlogAuthorStoreRequest $request, $id)
    {
        $author = BlogAuthor::find($id);

        if (!$author) {
            return response()->json(['message' => 'Author not found'], 404);
        }

        $author->update([
            'name' => $request->input('name'),
            'role' => $request->input('role'),
            'description' => $request->input('description'),
            'avatar_url' => $request->input('avatar_url'),
            'socials' => $this->normalizeSocials($request->input('socials')),
        ]);

        return response()->json([
            'message' => 'Author updated successfully',
            'data' => $author,
        ], 200);
    }

    public function destroy($id)
    {
        $author = BlogAuthor::find($id);

        if (!$author) {
            return response()->json(['message' => 'Author not found'], 404);
        }

        $author->delete();

        return response()->json([
            'message' => 'Author deleted successfully',
        ], 200);
    }
}
