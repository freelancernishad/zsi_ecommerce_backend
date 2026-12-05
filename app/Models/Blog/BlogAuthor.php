<?php

namespace App\Models\Blog;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BlogAuthor extends Model
{
    use HasFactory;

    protected $table = 'blog_authors';

    protected $fillable = [
        'name',
        'role',
        'description',
        'avatar_url',
        'socials',
    ];

    protected $casts = [
        'socials' => 'array',
    ];

    public function posts()
    {
        return $this->hasMany(BlogPost::class, 'author_id');
    }
}
