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
     * What the public may see: published posts, and scheduled posts whose date has come.
     * The date is a day in the time zone of the store.
     */
    public function scopeLive($query)
    {
        $zone = \App\Models\SiteSetting::where('key', 'timezone')->value('value');
        $tomorrow = now(in_array($zone, timezone_identifiers_list(), true) ? $zone : null)->addDay()->toDateString();

        return $query->where(fn ($q) => $q
            ->where(fn ($p) => $p->where('status', 'published')
                ->where(fn ($d) => $d->whereNull('published_at')->orWhere('published_at', '<', $tomorrow)))
            ->orWhere(fn ($p) => $p->where('status', 'scheduled')->where('published_at', '<', $tomorrow)));
    }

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
