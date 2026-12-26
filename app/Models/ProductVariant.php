<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'product_id', 
        'combination_label', 
        'title',
        'description',
        'aplus_description',
        'price', 
        'discount_price', 
        'sku', 
        'available_quantity',
        'stock',
        'rating',
        'review_count',
        'rating_scope',
        'availability_text',
        'weight',
        'dimensions',
        'color', 
        'size', 
        'image',
        'images',
        'price_adjustment',
        'cj_vid',
        'cj_variant_sku',
        'cj_weight',
        'amazon_asin',
        'amazon_variant_sku',
        'aliexpress_sku_id',
        'aliexpress_variant_sku',
        'walmart_variant_id',
        'walmart_variant_sku',
        'alibaba_sku_id',
        'alibaba_variant_sku',
        'supplier_shipping_cost',
        'last_synced_at',
    ];

    protected $hidden = [
        'cj_vid',
        'cj_variant_sku',
        'cj_weight',
        'amazon_asin',
        'amazon_variant_sku',
        'aliexpress_sku_id',
        'aliexpress_variant_sku',
        'walmart_variant_id',
        'walmart_variant_sku',
        'alibaba_sku_id',
        'alibaba_variant_sku',
        'supplier_shipping_cost',
    ];

    protected $casts = [
        'images' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class, 'variant_id');
    }

    /** available_quantity is the one real number; the older stock column only counts when it is not loaded. */
    public function getStockAttribute($value)
    {
        return $this->attributes['available_quantity'] ?? $value;
    }

    protected static function booted()
    {
        static::saving(function ($variant) {
            if ($variant->isDirty('available_quantity') && array_key_exists('stock', $variant->getAttributes())) {
                $variant->stock = $variant->available_quantity;
            }
        });

        static::deleting(function ($variant) {
            Cart::where('variant_id', $variant->id)->delete();
        });
    }
}
