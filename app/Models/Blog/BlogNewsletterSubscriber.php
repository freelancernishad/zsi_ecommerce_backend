<?php

namespace App\Models\Blog;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BlogNewsletterSubscriber extends Model
{
    use HasFactory;

    protected $table = 'blog_newsletter_subscribers';

    protected $fillable = ['email'];
}
