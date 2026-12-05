<?php

namespace App\Http\Controllers\Common\Blogs\BlogNewsletter;

use App\Http\Controllers\Controller;
use App\Models\Blog\BlogNewsletterSubscriber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class BlogNewsletterController extends Controller
{
    public function subscribe(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first('email') ?: 'Please enter a valid email address.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $email = strtolower(trim((string) $request->input('email')));

        $existing = BlogNewsletterSubscriber::where('email', $email)->first();
        if ($existing) {
            return response()->json([
                'success' => true,
                'already_subscribed' => true,
                'message' => 'You are already subscribed to our newsletter!',
            ], 200);
        }

        BlogNewsletterSubscriber::create(['email' => $email]);

        return response()->json([
            'success' => true,
            'already_subscribed' => false,
            'message' => 'Successfully subscribed to our newsletter!',
        ], 201);
    }
}
