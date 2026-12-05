<?php

namespace App\Models\Blog;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BlogPost extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'slug',
        'excerpt',
        'content',
        'banner_image',
        'author_id',
        'status',
        'published_at',
        'tags',
        'views',
        'focus_keyword',
        'meta_title',
        'meta_description',
        'canonical_url',
    ];

    protected $casts = [
        'published_at' => 'date:Y-m-d',
        'views' => 'integer',
    ];

    /**
     * Many-to-many with BlogCategory
     */
    public function categories()
    {
        return $this->belongsToMany(BlogCategory::class, 'blog_category_blog_post', 'blog_post_id', 'blog_category_id');
    }

    /**
     * Belongs to BlogAuthor
     */
    public function author()
    {
        return $this->belongsTo(BlogAuthor::class, 'author_id');
    }
}
