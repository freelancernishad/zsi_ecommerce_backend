<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class ProductsExport extends DefaultValueBinder implements FromQuery, WithHeadings, WithMapping, WithCustomStartCell, WithEvents, WithTitle, WithCustomValueBinder
{
    public function bindValue(Cell $cell, $value) {
        if (is_string($value)) { $cell->setValueExplicit($value, DataType::TYPE_STRING); return true; }
        return parent::bindValue($cell, $value);
    }
    public const AVAILABLE_COLUMNS = [
        // Basic Information
        'id'                    => 'Product ID',
        'name'                  => 'Product Name',
        'slug'                  => 'Slug',
        'sku'                   => 'SKU',
        'barcode'               => 'Barcode',
        'status'                => 'Status',
        'import_source'         => 'Import Source',
        'tags'                  => 'Tags',
        'short_description'     => 'Short Description',
        'description'           => 'Full Description',

        // Pricing & Profit
        'price'                 => 'Regular Price ($)',
        'sale_price'            => 'Sale Price ($)',
        'original_price'        => 'Original Price ($)',
        'cost_per_item'         => 'Cost Per Item ($)',
        'profit_margin'         => 'Profit Margin',
        'sync_markup_type'      => 'Sync Markup Type',
        'sync_markup_value'     => 'Sync Markup Value',
        'charge_tax'            => 'Charge Tax',

        // Inventory, Shipping & Policies
        'stock_quantity'        => 'Quantity',
        'stock_status'          => 'Stock Status',
        'continue_selling'      => 'Continue Selling Out of Stock',
        'is_physical'           => 'Is Physical Product',
        'weight'                => 'Weight',
        'weight_unit'           => 'Weight Unit',
        'height'                => 'Height',
        'height_unit'           => 'Height Unit',
        'width'                 => 'Width',
        'width_unit'            => 'Width Unit',
        'size_guide'            => 'Size Guide',
        'shipping_policy'       => 'Shipping Policy',
        'return_policy'         => 'Return Policy',

        // Sales & Ratings (Relational Aggregates)
        'total_sale'            => 'Total Sold',
        'revenue'               => 'Revenue ($)',
        'orders_count'          => 'Order Items Count',
        'rating'                => 'Rating',
        'review_count'          => 'Review Count',
        'local_reviews_count'   => 'Local Reviews Count',
        'imported_rating'       => 'Imported Rating',
        'imported_review_count' => 'Imported Review Count',

        // Categories & Brand (Relational)
        'category_id'           => 'Category ID',
        'category'              => 'Category Name',
        'category_slug'         => 'Category Slug',
        'all_categories'        => 'All Assigned Categories',
        'sub_category_id'       => 'Sub Category ID',
        'sub_category'          => 'Sub Category Name',
        'sub_sub_category_id'   => 'Sub-Sub Category ID',
        'sub_sub_category'      => 'Sub-Sub Category Name',
        'brand_id'              => 'Brand ID',
        'brand'                 => 'Brand Name',
        'brand_slug'            => 'Brand Slug',

        // Variants & Media (Relational)
        'primary_image'         => 'Primary Image URL',
        'all_images'            => 'All Image URLs',
        'images_count'          => 'Images Count',
        'variant_options'       => 'Variant Options',
        'variants_count'        => 'Variants Count',
        'variant_skus'          => 'Variant SKUs',
        'variant_labels'        => 'Variant Combinations',
        'variant_colors'        => 'Variant Colors',
        'variant_sizes'         => 'Variant Sizes',
        'variant_price_range'   => 'Variant Price Range ($)',
        'variant_total_stock'   => 'Variant Total Stock',

        // SEO & URL
        'url_handle'            => 'URL Handle',
        'seo_title'             => 'SEO Title',
        'seo_description'       => 'SEO Description',
        'meta_title'            => 'Meta Title',
        'meta_description'      => 'Meta Description',

        // Supplier & Sync (CJ / Amazon / AliExpress / Walmart)
        'is_cj_product'         => 'Is CJ Product',
        'cj_product_id'         => 'CJ Product ID',
        'cj_spu'                => 'CJ SPU',
        'cj_delivery_cycle'     => 'CJ Delivery Cycle',
        'cj_synced_at'          => 'CJ Synced At',
        'is_amazon_product'     => 'Is Amazon Product',
        'amazon_asin'           => 'Amazon ASIN',
        'amazon_url'            => 'Amazon URL',
        'amazon_synced_at'      => 'Amazon Synced At',
        'is_aliexpress_product' => 'Is AliExpress Product',
        'aliexpress_product_id' => 'AliExpress Product ID',
        'aliexpress_url'        => 'AliExpress URL',
        'aliexpress_store_name' => 'AliExpress Store Name',
        'aliexpress_synced_at'  => 'AliExpress Synced At',
        'is_walmart_product'    => 'Is Walmart Product',
        'walmart_item_id'       => 'Walmart Item ID',
        'walmart_upc'           => 'Walmart UPC',
        'walmart_product_url'   => 'Walmart Product URL',
        'walmart_synced_at'     => 'Walmart Synced At',

        // Timestamps
        'created_at'            => 'Date Added',
        'updated_at'            => 'Last Updated',
    ];

    protected const COLUMN_GROUP_MAP = [
        // Basic
        'id' => 'basic', 'name' => 'basic', 'slug' => 'basic', 'sku' => 'basic', 'barcode' => 'basic',
        'status' => 'basic', 'import_source' => 'basic', 'tags' => 'basic',
        'short_description' => 'basic', 'description' => 'basic',
        // Pricing
        'price' => 'pricing', 'sale_price' => 'pricing', 'original_price' => 'pricing',
        'cost_per_item' => 'pricing', 'profit_margin' => 'pricing',
        'sync_markup_type' => 'pricing', 'sync_markup_value' => 'pricing', 'charge_tax' => 'pricing',
        // Inventory
        'stock_quantity' => 'inventory', 'stock_status' => 'inventory',
        'continue_selling' => 'inventory', 'is_physical' => 'inventory',
        'weight' => 'inventory', 'weight_unit' => 'inventory', 'height' => 'inventory',
        'height_unit' => 'inventory', 'width' => 'inventory', 'width_unit' => 'inventory',
        'size_guide' => 'inventory', 'shipping_policy' => 'inventory', 'return_policy' => 'inventory',
        // Sales
        'total_sale' => 'sales', 'revenue' => 'sales', 'orders_count' => 'sales',
        'rating' => 'sales', 'review_count' => 'sales', 'local_reviews_count' => 'sales',
        'imported_rating' => 'sales', 'imported_review_count' => 'sales',
        // Taxonomy
        'category_id' => 'taxonomy', 'category' => 'taxonomy', 'category_slug' => 'taxonomy',
        'all_categories' => 'taxonomy', 'sub_category_id' => 'taxonomy', 'sub_category' => 'taxonomy',
        'sub_sub_category_id' => 'taxonomy', 'sub_sub_category' => 'taxonomy',
        'brand_id' => 'taxonomy', 'brand' => 'taxonomy', 'brand_slug' => 'taxonomy',
        // Variants & Media
        'primary_image' => 'variants_media', 'all_images' => 'variants_media', 'images_count' => 'variants_media',
        'variant_options' => 'variants_media', 'variants_count' => 'variants_media',
        'variant_skus' => 'variants_media', 'variant_labels' => 'variants_media',
        'variant_colors' => 'variants_media', 'variant_sizes' => 'variants_media',
        'variant_price_range' => 'variants_media', 'variant_total_stock' => 'variants_media',
        // SEO
        'url_handle' => 'seo', 'seo_title' => 'seo', 'seo_description' => 'seo',
        'meta_title' => 'seo', 'meta_description' => 'seo',
        // Supplier
        'is_cj_product' => 'supplier', 'cj_product_id' => 'supplier', 'cj_spu' => 'supplier',
        'cj_delivery_cycle' => 'supplier', 'cj_synced_at' => 'supplier',
        'is_amazon_product' => 'supplier', 'amazon_asin' => 'supplier', 'amazon_url' => 'supplier',
        'amazon_synced_at' => 'supplier', 'is_aliexpress_product' => 'supplier',
        'aliexpress_product_id' => 'supplier', 'aliexpress_url' => 'supplier',
        'aliexpress_store_name' => 'supplier', 'aliexpress_synced_at' => 'supplier',
        'is_walmart_product' => 'supplier', 'walmart_item_id' => 'supplier',
        'walmart_upc' => 'supplier', 'walmart_product_url' => 'supplier', 'walmart_synced_at' => 'supplier',
        // Timestamps
        'created_at' => 'timestamps', 'updated_at' => 'timestamps',
    ];

    protected const GROUP_THEMES = [
        'basic' => [
            'label'      => 'BASIC INFORMATION',
            'groupBg'    => 'FF1E40AF',
            'headerBg'   => 'FFDBEAFE',
            'headerText' => 'FF1E3A8A',
            'cellBg'     => 'FFF8FAFF',
        ],
        'pricing' => [
            'label'      => 'PRICING & PROFIT',
            'groupBg'    => 'FF047857',
            'headerBg'   => 'FFD1FAE5',
            'headerText' => 'FF065F46',
            'cellBg'     => 'FFF2FDF7',
        ],
        'inventory' => [
            'label'      => 'INVENTORY & SHIPPING',
            'groupBg'    => 'FFB45309',
            'headerBg'   => 'FFFEF3C7',
            'headerText' => 'FF92400E',
            'cellBg'     => 'FFFFFCF0',
        ],
        'sales' => [
            'label'      => 'SALES & RATINGS',
            'groupBg'    => 'FF6D28D9',
            'headerBg'   => 'FFEDE9FE',
            'headerText' => 'FF5B21B6',
            'cellBg'     => 'FFFAF8FF',
        ],
        'taxonomy' => [
            'label'      => 'CATEGORIES & BRAND',
            'groupBg'    => 'FF0F766E',
            'headerBg'   => 'FFCCFBF1',
            'headerText' => 'FF115E59',
            'cellBg'     => 'FFF2FEFC',
        ],
        'variants_media' => [
            'label'      => 'VARIANTS & MEDIA',
            'groupBg'    => 'FFBE185D',
            'headerBg'   => 'FFFCE7F3',
            'headerText' => 'FF9D174D',
            'cellBg'     => 'FFFFF5F9',
        ],
        'seo' => [
            'label'      => 'SEO & URL',
            'groupBg'    => 'FF0369A1',
            'headerBg'   => 'FFE0F2FE',
            'headerText' => 'FF075985',
            'cellBg'     => 'FFF4FAFF',
        ],
        'supplier' => [
            'label'      => 'SUPPLIER & SYNC',
            'groupBg'    => 'FF334155',
            'headerBg'   => 'FFE2E8F0',
            'headerText' => 'FF1E293B',
            'cellBg'     => 'FFF8FAFC',
        ],
        'timestamps' => [
            'label'      => 'TIMESTAMPS',
            'groupBg'    => 'FF4338CA',
            'headerBg'   => 'FFE0E7FF',
            'headerText' => 'FF3730A3',
            'cellBg'     => 'FFF5F7FF',
        ],
    ];

    protected const LONG_TEXT_COLUMNS = [
        'description',
        'short_description',
        'size_guide',
        'shipping_policy',
        'return_policy',
        'seo_description',
        'meta_description',
        'all_images',
        'variant_options',
        'variant_labels',
        'variant_skus',
    ];

    protected const CURRENCY_COLUMNS = [
        'price',
        'sale_price',
        'original_price',
        'cost_per_item',
        'revenue',
    ];

    protected const NUMERIC_RIGHT_COLUMNS = [
        'id',
        'stock_quantity',
        'total_sale',
        'orders_count',
        'rating',
        'review_count',
        'local_reviews_count',
        'imported_rating',
        'imported_review_count',
        'category_id',
        'sub_category_id',
        'sub_sub_category_id',
        'brand_id',
        'images_count',
        'variants_count',
        'variant_total_stock',
        'weight',
        'height',
        'width',
        'sync_markup_value',
    ];

    protected const COLUMN_WIDTHS = [
        'id'                    => 12,
        'name'                  => 30,
        'slug'                  => 24,
        'sku'                   => 20,
        'barcode'               => 18,
        'status'                => 13,
        'import_source'         => 18,
        'tags'                  => 22,
        'short_description'     => 34,
        'description'           => 38,
        'price'                 => 16,
        'sale_price'            => 16,
        'original_price'        => 16,
        'cost_per_item'         => 17,
        'profit_margin'         => 15,
        'sync_markup_type'      => 17,
        'sync_markup_value'     => 17,
        'charge_tax'            => 13,
        'stock_quantity'        => 12,
        'stock_status'          => 18,
        'continue_selling'      => 18,
        'is_physical'           => 15,
        'weight'                => 12,
        'weight_unit'           => 12,
        'height'                => 12,
        'height_unit'           => 12,
        'width'                 => 12,
        'width_unit'            => 12,
        'size_guide'            => 30,
        'shipping_policy'       => 30,
        'return_policy'         => 30,
        'total_sale'            => 13,
        'revenue'               => 16,
        'orders_count'          => 16,
        'rating'                => 11,
        'review_count'          => 14,
        'local_reviews_count'   => 17,
        'imported_rating'       => 16,
        'imported_review_count' => 19,
        'category_id'           => 13,
        'category'              => 22,
        'category_slug'         => 22,
        'all_categories'        => 28,
        'sub_category_id'       => 15,
        'sub_category'          => 22,
        'sub_sub_category_id'   => 17,
        'sub_sub_category'      => 22,
        'brand_id'              => 12,
        'brand'                 => 18,
        'brand_slug'            => 18,
        'primary_image'         => 30,
        'all_images'            => 34,
        'images_count'          => 14,
        'variant_options'       => 30,
        'variants_count'        => 15,
        'variant_skus'          => 28,
        'variant_labels'        => 28,
        'variant_colors'        => 20,
        'variant_sizes'         => 18,
        'variant_price_range'   => 20,
        'variant_total_stock'   => 18,
        'url_handle'            => 24,
        'seo_title'             => 26,
        'seo_description'       => 34,
        'meta_title'            => 26,
        'meta_description'      => 34,
        'is_cj_product'         => 14,
        'cj_product_id'         => 20,
        'cj_spu'                => 18,
        'cj_delivery_cycle'     => 18,
        'cj_synced_at'          => 20,
        'is_amazon_product'     => 16,
        'amazon_asin'           => 16,
        'amazon_url'            => 28,
        'amazon_synced_at'      => 20,
        'is_aliexpress_product' => 18,
        'aliexpress_product_id' => 20,
        'aliexpress_url'        => 28,
        'aliexpress_store_name' => 22,
        'aliexpress_synced_at'  => 20,
        'is_walmart_product'    => 17,
        'walmart_item_id'       => 18,
        'walmart_upc'           => 18,
        'walmart_product_url'   => 28,
        'walmart_synced_at'     => 20,
        'created_at'            => 20,
        'updated_at'            => 20,
    ];

    protected Builder $query;

    /** @var string[] */
    protected array $columns;

    protected string $scopeLabel;

    /**
     * @param Builder  $query
     * @param string[] $columns
     * @param string   $scopeLabel
     */
    public function __construct(Builder $query, array $columns, string $scopeLabel = 'Filtered Products')
    {
        $this->query = $query;
        $this->scopeLabel = $scopeLabel;
        $this->columns = array_values(array_filter(
            $columns,
            fn ($col) => isset(self::AVAILABLE_COLUMNS[$col])
        ));

        if (empty($this->columns)) {
            $this->columns = array_keys(self::AVAILABLE_COLUMNS);
        }
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function title(): string
    {
        return 'Products Export';
    }

    /**
     * Row 1: Main Title Banner
     * Row 2: Export Metadata Sub-header
     * Row 3: Color-coded Section/Group Sub-headers
     * Row 4: Column Headers (startCell)
     * Row 5+: Product Data
     */
    public function startCell(): string
    {
        return 'A4';
    }

    public function headings(): array
    {
        return array_map(
            fn (string $col) => self::AVAILABLE_COLUMNS[$col],
            $this->columns
        );
    }

    public function map($product): array
    {
        $row = [];

        foreach ($this->columns as $col) {
            $row[] = match ($col) {
                // Basic Information
                'id'                    => $product->id,
                'name'                  => (string) ($product->name ?? ''),
                'slug'                  => (string) ($product->slug ?? ''),
                'sku'                   => (string) ($product->sku ?? ''),
                'barcode'               => (string) ($product->barcode ?? ''),
                'status'                => $this->formatStatus($product->status),
                'import_source'         => $this->formatSource($product),
                'tags'                  => $this->formatTags($product->tags),
                'short_description'     => $this->formatPlainText($product->short_description, 180),
                'description'           => $this->formatPlainText($product->description, 260),

                // Pricing & Profit
                'price'                 => $product->price !== null ? round((float) $product->price, 2) : null,
                'sale_price'            => $product->sale_price !== null ? round((float) $product->sale_price, 2) : null,
                'original_price'        => $product->original_price !== null ? round((float) $product->original_price, 2) : null,
                'cost_per_item'         => $product->cost_per_item !== null ? round((float) $product->cost_per_item, 2) : null,
                'profit_margin'         => $this->formatProfitMargin($product),
                'sync_markup_type'      => (string) ($product->sync_markup_type ?? ''),
                'sync_markup_value'     => $product->sync_markup_value !== null ? round((float) $product->sync_markup_value, 2) : null,
                'charge_tax'            => $this->formatBool($product->charge_tax),

                // Inventory, Shipping & Policies
                'stock_quantity'        => (int) ($product->stock_quantity ?? 0),
                'stock_status'          => $this->formatStockStatus((int) ($product->stock_quantity ?? 0)),
                'continue_selling'      => $this->formatBool($product->continue_selling),
                'is_physical'           => $this->formatBool($product->is_physical),
                'weight'                => $product->weight !== null && $product->weight !== '' ? (float) $product->weight : null,
                'weight_unit'           => (string) ($product->weight_unit ?? ''),
                'height'                => $product->height !== null && $product->height !== '' ? (float) $product->height : null,
                'height_unit'           => (string) ($product->height_unit ?? ''),
                'width'                 => $product->width !== null && $product->width !== '' ? (float) $product->width : null,
                'width_unit'            => (string) ($product->width_unit ?? ''),
                'size_guide'            => $this->formatPlainText($product->size_guide, 180),
                'shipping_policy'       => $this->formatPlainText($product->shipping_policy, 180),
                'return_policy'         => $this->formatPlainText($product->return_policy, 180),

                // Sales & Ratings
                'total_sale'            => (int) ($product->order_items_sum_quantity ?? $product->total_sale ?? 0),
                'revenue'               => round((float) ($product->revenue ?? 0), 2),
                'orders_count'          => (int) ($product->order_items_count ?? 0),
                'rating'                => $product->rating !== null ? round((float) $product->rating, 2) : 0,
                'review_count'          => (int) ($product->review_count ?? 0),
                'local_reviews_count'   => (int) ($product->reviews_count ?? 0),
                'imported_rating'       => $product->imported_rating !== null ? round((float) $product->imported_rating, 2) : null,
                'imported_review_count' => $product->imported_review_count !== null ? (int) $product->imported_review_count : null,

                // Categories & Brand (Relational)
                'category_id'           => $product->category_id,
                'category'              => $product->category?->name ?? 'Uncategorized',
                'category_slug'         => (string) ($product->category?->slug ?? ''),
                'all_categories'        => $this->formatAllCategories($product),
                'sub_category_id'       => $product->sub_category_id,
                'sub_category'          => (string) ($product->subCategory?->name ?? ''),
                'sub_sub_category_id'   => $product->sub_sub_category_id,
                'sub_sub_category'      => (string) ($product->subSubCategory?->name ?? ''),
                'brand_id'              => $product->brand_id,
                'brand'                 => (string) ($product->brand?->name ?? ''),
                'brand_slug'            => (string) ($product->brand?->slug ?? ''),

                // Variants & Media (Relational)
                'primary_image'         => $this->formatPrimaryImage($product),
                'all_images'            => $this->formatAllImages($product),
                'images_count'          => $product->images_count ?? ($product->relationLoaded('images') ? $product->images->count() : 0),
                'variant_options'       => $this->truncateText($this->formatJsonValue($product->variant_options), 220),
                'variants_count'        => $product->variants_count ?? ($product->relationLoaded('variants') ? $product->variants->count() : 0),
                'variant_skus'          => $this->truncateText($this->formatVariantField($product, 'sku'), 220),
                'variant_labels'        => $this->truncateText($this->formatVariantField($product, 'combination_label'), 220),
                'variant_colors'        => $this->formatVariantField($product, 'color', true),
                'variant_sizes'         => $this->formatVariantField($product, 'size', true),
                'variant_price_range'   => $this->formatVariantPriceRange($product),
                'variant_total_stock'   => $this->formatVariantTotalStock($product),

                // SEO & URL
                'url_handle'            => (string) ($product->url_handle ?? ''),
                'seo_title'             => (string) ($product->seo_title ?? ''),
                'seo_description'       => $this->formatPlainText($product->seo_description, 200),
                'meta_title'            => (string) ($product->meta_title ?? ''),
                'meta_description'      => $this->formatPlainText($product->meta_description, 200),

                // Supplier & Sync
                'is_cj_product'         => $this->formatBool($product->is_cj_product),
                'cj_product_id'         => (string) ($product->cj_product_id ?? ''),
                'cj_spu'                => (string) ($product->cj_spu ?? ''),
                'cj_delivery_cycle'     => (string) ($product->cj_delivery_cycle ?? ''),
                'cj_synced_at'          => $this->formatDateTime($product->cj_synced_at),
                'is_amazon_product'     => $this->formatBool($product->is_amazon_product),
                'amazon_asin'           => (string) ($product->amazon_asin ?? ''),
                'amazon_url'            => (string) ($product->amazon_url ?? ''),
                'amazon_synced_at'      => $this->formatDateTime($product->amazon_synced_at),
                'is_aliexpress_product' => $this->formatBool($product->is_aliexpress_product),
                'aliexpress_product_id' => (string) ($product->aliexpress_product_id ?? ''),
                'aliexpress_url'        => (string) ($product->aliexpress_url ?? ''),
                'aliexpress_store_name' => (string) ($product->aliexpress_store_name ?? ''),
                'aliexpress_synced_at'  => $this->formatDateTime($product->aliexpress_synced_at),
                'is_walmart_product'    => $this->formatBool($product->is_walmart_product),
                'walmart_item_id'       => (string) ($product->walmart_item_id ?? ''),
                'walmart_upc'           => (string) ($product->walmart_upc ?? ''),
                'walmart_product_url'   => (string) ($product->walmart_product_url ?? ''),
                'walmart_synced_at'     => $this->formatDateTime($product->walmart_synced_at),

                // Timestamps
                'created_at'            => $this->formatDateTime($product->created_at),
                'updated_at'            => $this->formatDateTime($product->updated_at),

                default                 => '',
            };
        }

        return $row;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $colCount = count($this->columns);
                $lastColLetter = Coordinate::stringFromColumnIndex($colCount);
                $highestRow = max(4, $sheet->getHighestRow());
                $dataRowsCount = max(0, $highestRow - 4);

                // ------------------------------------------------------------
                // 1. Row 1: Main Title Header Banner
                // ------------------------------------------------------------
                $sheet->mergeCells("A1:{$lastColLetter}1");
                $sheet->setCellValue('A1', \App\Services\PageSeoSyncService::resolveTenantBranding()['storeName'] . ' — Product Catalog Export');
                $sheet->getRowDimension(1)->setRowHeight(34);
                $sheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
                    'font' => [
                        'name'  => 'Calibri',
                        'bold'  => true,
                        'size'  => 15,
                        'color' => ['argb' => 'FFFFFFFF'],
                    ],
                    'fill' => [
                        'fillType'   => Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FF0F172A'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                        'indent'     => 1,
                    ],
                ]);

                // ------------------------------------------------------------
                // 2. Row 2: Sub-Header Metadata Banner
                // ------------------------------------------------------------
                $sheet->mergeCells("A2:{$lastColLetter}2");
                $generatedAt = now()->format('M d, Y · h:i A');
                $sheet->setCellValue(
                    'A2',
                    "Generated: {$generatedAt}   |   Scope: {$this->scopeLabel}   |   Total Products: {$dataRowsCount}   |   Exported Columns: {$colCount}"
                );
                $sheet->getRowDimension(2)->setRowHeight(22);
                $sheet->getStyle("A2:{$lastColLetter}2")->applyFromArray([
                    'font' => [
                        'name'   => 'Calibri',
                        'italic' => true,
                        'size'   => 10,
                        'color'  => ['argb' => 'FFCBD5E1'],
                    ],
                    'fill' => [
                        'fillType'   => Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FF1E293B'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                        'indent'     => 1,
                    ],
                ]);

                // ------------------------------------------------------------
                // 3. Row 3: Color-coded Section / Group Sub-headers (Merged)
                // ------------------------------------------------------------
                $sheet->getRowDimension(3)->setRowHeight(22);
                $groupSpans = $this->computeGroupSpans();
                foreach ($groupSpans as $span) {
                    $startCol = Coordinate::stringFromColumnIndex($span['start']);
                    $endCol = Coordinate::stringFromColumnIndex($span['end']);
                    $theme = self::GROUP_THEMES[$span['group']] ?? self::GROUP_THEMES['basic'];

                    if ($span['end'] > $span['start']) {
                        $sheet->mergeCells("{$startCol}3:{$endCol}3");
                    }
                    $sheet->setCellValue("{$startCol}3", $theme['label']);
                    $sheet->getStyle("{$startCol}3:{$endCol}3")->applyFromArray([
                        'font' => [
                            'name'  => 'Calibri',
                            'bold'  => true,
                            'size'  => 9.5,
                            'color' => ['argb' => 'FFFFFFFF'],
                        ],
                        'fill' => [
                            'fillType'   => Fill::FILL_SOLID,
                            'startColor' => ['argb' => $theme['groupBg']],
                        ],
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical'   => Alignment::VERTICAL_CENTER,
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color'       => ['argb' => 'FFFFFFFF'],
                            ],
                        ],
                    ]);
                }

                // ------------------------------------------------------------
                // 4. Row 4: Column Headers (Color-matched to each group)
                // ------------------------------------------------------------
                $sheet->getRowDimension(4)->setRowHeight(26);
                foreach ($this->columns as $idx => $colKey) {
                    $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
                    $group = self::COLUMN_GROUP_MAP[$colKey] ?? 'basic';
                    $theme = self::GROUP_THEMES[$group] ?? self::GROUP_THEMES['basic'];

                    // Compact controlled column width (never lets description blow up!)
                    $width = self::COLUMN_WIDTHS[$colKey] ?? 18;
                    $sheet->getColumnDimension($colLetter)->setWidth($width);

                    $sheet->getStyle("{$colLetter}4")->applyFromArray([
                        'font' => [
                            'name'  => 'Calibri',
                            'bold'  => true,
                            'size'  => 10.5,
                            'color' => ['argb' => $theme['headerText']],
                        ],
                        'fill' => [
                            'fillType'   => Fill::FILL_SOLID,
                            'startColor' => ['argb' => $theme['headerBg']],
                        ],
                        'alignment' => [
                            'horizontal' => in_array($colKey, self::CURRENCY_COLUMNS, true) || in_array($colKey, self::NUMERIC_RIGHT_COLUMNS, true)
                                ? Alignment::HORIZONTAL_RIGHT
                                : Alignment::HORIZONTAL_LEFT,
                            'vertical'   => Alignment::VERTICAL_CENTER,
                            'wrapText'   => true,
                        ],
                        'borders' => [
                            'top' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color'       => ['argb' => 'FFCBD5E1'],
                            ],
                            'bottom' => [
                                'borderStyle' => Border::BORDER_MEDIUM,
                                'color'       => ['argb' => $theme['groupBg']],
                            ],
                            'left' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color'       => ['argb' => 'FFCBD5E1'],
                            ],
                            'right' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color'       => ['argb' => 'FFCBD5E1'],
                            ],
                        ],
                    ]);
                }

                // ------------------------------------------------------------
                // 5. Data Rows (Row 5+): Soft Group Column Tints, Formats, Badges
                // ------------------------------------------------------------
                if ($highestRow >= 5) {
                    // Base font & thin grid border for all data cells
                    $sheet->getStyle("A5:{$lastColLetter}{$highestRow}")->applyFromArray([
                        'font' => [
                            'name'  => 'Calibri',
                            'size'  => 10,
                            'color' => ['argb' => 'FF1E293B'],
                        ],
                        'alignment' => [
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color'       => ['argb' => 'FFE2E8F0'],
                            ],
                        ],
                    ]);

                    // Apply column-level alignment, number format, wrapText, and soft group tint
                    $hasLongText = false;
                    foreach ($this->columns as $idx => $colKey) {
                        $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
                        $colRange = "{$colLetter}5:{$colLetter}{$highestRow}";
                        $group = self::COLUMN_GROUP_MAP[$colKey] ?? 'basic';
                        $theme = self::GROUP_THEMES[$group] ?? self::GROUP_THEMES['basic'];

                        // Distinct soft pastel column fill per group
                        $sheet->getStyle($colRange)->getFill()
                            ->setFillType(Fill::FILL_SOLID)
                            ->getStartColor()->setARGB($theme['cellBg']);

                        if (in_array($colKey, self::CURRENCY_COLUMNS, true)) {
                            $sheet->getStyle($colRange)->getNumberFormat()
                                ->setFormatCode(NumberFormat::FORMAT_CURRENCY_USD_INTEGER === '$#,##0' ? '$#,##0.00' : '$#,##0.00');
                            $sheet->getStyle($colRange)->getAlignment()
                                ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                        } elseif (in_array($colKey, self::NUMERIC_RIGHT_COLUMNS, true)) {
                            $sheet->getStyle($colRange)->getAlignment()
                                ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                        } elseif (in_array($colKey, ['status', 'stock_status', 'profit_margin'], true)) {
                            $sheet->getStyle($colRange)->getAlignment()
                                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                        }

                        if (in_array($colKey, self::LONG_TEXT_COLUMNS, true) || $colKey === 'name') {
                            $sheet->getStyle($colRange)->getAlignment()->setWrapText(true);
                            if (in_array($colKey, self::LONG_TEXT_COLUMNS, true)) {
                                $hasLongText = true;
                            }
                        }
                    }

                    // Set crisp, compact row height so descriptions never stretch rows too tall
                    $dataRowHeight = $hasLongText ? 30 : 22;
                    $statusIdx = array_search('status', $this->columns, true);
                    $stockStatusIdx = array_search('stock_status', $this->columns, true);
                    $statusCol = $statusIdx !== false ? Coordinate::stringFromColumnIndex($statusIdx + 1) : null;
                    $stockCol = $stockStatusIdx !== false ? Coordinate::stringFromColumnIndex($stockStatusIdx + 1) : null;

                    for ($r = 5; $r <= $highestRow; $r++) {
                        $sheet->getRowDimension($r)->setRowHeight($dataRowHeight);

                        // Subtle alternating white row on odd rows for clean readability
                        if ($r % 2 === 1) {
                            $sheet->getStyle("A{$r}:{$lastColLetter}{$r}")->getFill()
                                ->setFillType(Fill::FILL_SOLID)
                                ->getStartColor()->setARGB('FFFFFFFF');
                        }

                        // Color-coded Status badge cell
                        if ($statusCol !== null) {
                            $val = (string) $sheet->getCell("{$statusCol}{$r}")->getValue();
                            $badge = match ($val) {
                                'Active'   => ['bg' => 'FFDCFCE7', 'fg' => 'FF15803D'],
                                'Draft'    => ['bg' => 'FFF1F5F9', 'fg' => 'FF475569'],
                                'Archived' => ['bg' => 'FFFEF3C7', 'fg' => 'FFB45309'],
                                default    => null,
                            };
                            if ($badge) {
                                $sheet->getStyle("{$statusCol}{$r}")->applyFromArray([
                                    'font' => ['bold' => true, 'color' => ['argb' => $badge['fg']]],
                                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $badge['bg']]],
                                ]);
                            }
                        }

                        // Color-coded Stock Status badge cell
                        if ($stockCol !== null) {
                            $val = (string) $sheet->getCell("{$stockCol}{$r}")->getValue();
                            $badge = match ($val) {
                                'In Stock'         => ['bg' => 'FFDCFCE7', 'fg' => 'FF15803D'],
                                'Limited in Stock' => ['bg' => 'FFFEF3C7', 'fg' => 'FFB45309'],
                                'Out of Stock'     => ['bg' => 'FFFEE2E2', 'fg' => 'FFB91C1C'],
                                default            => null,
                            };
                            if ($badge) {
                                $sheet->getStyle("{$stockCol}{$r}")->applyFromArray([
                                    'font' => ['bold' => true, 'color' => ['argb' => $badge['fg']]],
                                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $badge['bg']]],
                                ]);
                            }
                        }
                    }
                }

                // Freeze panes below Row 4 headers & enable AutoFilter on Row 4
                $sheet->freezePane('A5');
                $sheet->setAutoFilter("A4:{$lastColLetter}{$highestRow}");
                $sheet->setShowGridlines(true);
            },
        ];
    }

    /**
     * Compute contiguous spans of columns that belong to the same group for Row 3 merged sub-headers.
     *
     * @return array<int, array{group: string, start: int, end: int}>
     */
    protected function computeGroupSpans(): array
    {
        $spans = [];
        $currentGroup = null;
        $startIdx = 1;

        foreach ($this->columns as $idx => $colKey) {
            $colNum = $idx + 1;
            $group = self::COLUMN_GROUP_MAP[$colKey] ?? 'basic';

            if ($group !== $currentGroup) {
                if ($currentGroup !== null) {
                    $spans[] = [
                        'group' => $currentGroup,
                        'start' => $startIdx,
                        'end'   => $colNum - 1,
                    ];
                }
                $currentGroup = $group;
                $startIdx = $colNum;
            }
        }

        if ($currentGroup !== null) {
            $spans[] = [
                'group' => $currentGroup,
                'start' => $startIdx,
                'end'   => count($this->columns),
            ];
        }

        return $spans;
    }

    protected function formatStatus(?string $status): string
    {
        return match ($status) {
            'published' => 'Active',
            'draft'     => 'Draft',
            'archived'  => 'Archived',
            default     => (string) ($status ?? ''),
        };
    }

    protected function formatSource($product): string
    {
        $sku = (string) ($product->sku ?? '');
        if ($product->import_source === 'amazon' || $product->is_amazon_product || !empty($product->amazon_asin) || str_starts_with($sku, 'AMZ-')) {
            return 'Amazon';
        }
        if ($product->import_source === 'cj' || $product->is_cj_product || !empty($product->cj_product_id)) {
            return 'CJ Dropshipping';
        }
        if ($product->import_source === 'aliexpress' || $product->is_aliexpress_product || !empty($product->aliexpress_product_id) || str_starts_with($sku, 'ALI-')) {
            return 'AliExpress';
        }
        if ($product->import_source === 'walmart' || $product->is_walmart_product || !empty($product->walmart_item_id)) {
            return 'Walmart';
        }
        if ($product->import_source === 'shopify') {
            return 'Shopify CSV';
        }

        return 'Manual';
    }

    protected function formatBool($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return (bool) $value ? 'Yes' : 'No';
    }

    protected function formatDateTime($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }

    protected function formatTags($tags): string
    {
        if (is_array($tags)) {
            return implode(', ', array_filter(array_map('strval', $tags)));
        }
        if (is_string($tags)) {
            return trim($tags);
        }

        return '';
    }

    protected function formatJsonValue($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }

        return (string) $value;
    }

    protected function formatProfitMargin($product): string
    {
        $cost = (float) ($product->cost_per_item ?? 0);
        $price = (float) ($product->price ?? 0);
        $markupType = $product->sync_markup_type;
        $markupVal = $product->sync_markup_value !== null ? (float) $product->sync_markup_value : null;

        if ($markupType === 'fixed' && $markupVal !== null) {
            $sign = $markupVal >= 0 ? '+' : '-';
            return sprintf('%s$%.2f', $sign, abs($markupVal));
        }

        if ($markupType === 'percentage' && $markupVal !== null) {
            $sign = $markupVal >= 0 ? '+' : '';
            return $sign . round($markupVal, 1) . '%';
        }

        if ($cost > 0 && $price > 0) {
            $pct = (($price - $cost) / $cost) * 100;
            $sign = $pct >= 0 ? '+' : '';
            return $sign . round($pct, 1) . '%';
        }

        return '';
    }

    protected function formatStockStatus(int $qty): string
    {
        if ($qty <= 0) {
            return 'Out of Stock';
        }
        if ($qty <= 10) {
            return 'Limited in Stock';
        }

        return 'In Stock';
    }

    protected function formatAllCategories($product): string
    {
        $names = [];
        if ($product->relationLoaded('categories') && $product->categories->isNotEmpty()) {
            foreach ($product->categories as $cat) {
                if (!empty($cat->name)) {
                    $names[] = $cat->name;
                }
            }
        }
        if ($product->relationLoaded('category') && $product->category?->name) {
            $names[] = $product->category->name;
        }

        $unique = array_values(array_unique($names));
        return implode(', ', $unique);
    }

    protected function formatPrimaryImage($product): string
    {
        if (!$product->relationLoaded('images') || $product->images->isEmpty()) {
            return '';
        }

        $primary = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        return (string) ($primary?->image_path ?? '');
    }

    protected function formatAllImages($product): string
    {
        if (!$product->relationLoaded('images') || $product->images->isEmpty()) {
            return '';
        }

        $joined = $product->images
            ->pluck('image_path')
            ->filter()
            ->implode(' | ');

        return $this->truncateText($joined, 260);
    }

    protected function formatVariantField($product, string $field, bool $unique = false): string
    {
        if (!$product->relationLoaded('variants') || $product->variants->isEmpty()) {
            return '';
        }

        $values = $product->variants
            ->pluck($field)
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn ($v) => $v !== '');

        if ($unique) {
            $values = $values->unique();
        }

        return $values->implode(', ');
    }

    protected function formatVariantPriceRange($product): string
    {
        if (!$product->relationLoaded('variants') || $product->variants->isEmpty()) {
            return '';
        }

        $prices = $product->variants
            ->map(function ($v) {
                $discount = (float) ($v->discount_price ?? 0);
                return $discount > 0 ? $discount : (float) ($v->price ?? 0);
            })
            ->filter(fn ($p) => $p > 0);

        if ($prices->isEmpty()) {
            return '';
        }

        $min = round($prices->min(), 2);
        $max = round($prices->max(), 2);

        return abs($min - $max) < 0.001
            ? number_format($min, 2, '.', '')
            : number_format($min, 2, '.', '') . ' - ' . number_format($max, 2, '.', '');
    }

    protected function formatVariantTotalStock($product): int
    {
        if (!$product->relationLoaded('variants') || $product->variants->isEmpty()) {
            return 0;
        }

        return (int) $product->variants->sum(function ($v) {
            return (int) ($v->available_quantity ?? $v->stock ?? 0);
        });
    }

    protected function formatPlainText(?string $html, int $maxLength = 240): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $clean = trim((string) preg_replace('/\s+/', ' ', $text));

        return $this->truncateText($clean, $maxLength);
    }

    protected function truncateText(string $text, int $maxLength): string
    {
        if ($maxLength <= 0 || mb_strlen($text, 'UTF-8') <= $maxLength) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $maxLength - 1, 'UTF-8')) . '…';
    }
}
