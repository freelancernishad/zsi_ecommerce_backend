<?php

namespace Tests\Feature;

use AliExpress\Services\AliExpressImportService;
use AliExpress\Services\AliExpressService;
use App\Models\Category;
use App\Models\Product;
use CjDropshipping\Services\CjDropshippingService;
use CjDropshipping\Services\CjImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Importing a product again keeps its saved markup, also 0; a new product gets 0% unless a margin was chosen or saved in Settings. */
class ReimportKeepsMarkupTest extends TestCase
{
    use RefreshDatabase;

    private function existing(string $column): void
    {
        $category = Category::forceCreate(['name' => 'Test', 'slug' => 'test']);
        (new Product())->forceFill(['name' => 'Desk lamp', 'slug' => 'desk-lamp', 'price' => 10, 'cost_per_item' => 10, 'status' => 'published',
            'category_id' => $category->id, 'sync_markup_type' => 'percentage', 'sync_markup_value' => 0, $column => 'OLD1'])->save();
    }

    /** A chosen 0: a new product sells at cost, an existing one keeps its saved markup, or the one its price shows. */
    private function assertZeroKeepsSaved(string $column, \Closure $import): void
    {
        $this->assertEqualsWithDelta(12.00, (float) $import('NEW2', 0.0)->fresh()->price, 0.001);
        Product::where($column, 'NEW2')->update(['sync_markup_type' => 'percentage', 'sync_markup_value' => 30]);
        $this->assertEqualsWithDelta(15.60, (float) $import('NEW2', 0.0)->fresh()->price, 0.001);
        Product::where($column, 'NEW2')->update(['sync_markup_type' => null, 'sync_markup_value' => null, 'price' => 15, 'cost_per_item' => 10]);
        $this->assertEqualsWithDelta(18.00, (float) $import('NEW2', 0.0)->fresh()->price, 0.001);
    }

    public function test_cj(): void
    {
        $this->existing('cj_product_id');
        $cj = $this->createMock(CjDropshippingService::class);
        $cj->method('getProductDetail')->willReturnCallback(fn ($id) => ['pid' => $id, 'productNameEn' => "Lamp {$id} for desks", 'sellPrice' => '12.00', 'variants' => []]);
        $import = new CjImportService($cj);

        $this->assertEqualsWithDelta(12.00, (float) $import->importCjProduct('OLD1')->fresh()->price, 0.001);
        $this->assertEqualsWithDelta(12.00, (float) $import->importCjProduct('NEW1')->fresh()->price, 0.001);
        $this->assertZeroKeepsSaved('cj_product_id', fn (string $id, ?float $margin) => $import->importCjProduct($id, $margin));
    }

    public function test_aliexpress(): void
    {
        $this->existing('aliexpress_product_id');
        $ali = $this->createMock(AliExpressService::class);
        $ali->method('getProductDetail')->willReturnCallback(fn ($id) => ['productId' => $id, 'title' => "Lamp {$id} for desks", 'costPrice' => 12.00]);
        $import = new AliExpressImportService($ali);

        $this->assertEqualsWithDelta(12.00, (float) $import->importAliExpressProduct('OLD1')->fresh()->price, 0.001);
        $this->assertEqualsWithDelta(12.00, (float) $import->importAliExpressProduct('NEW1')->fresh()->price, 0.001);
        $this->assertZeroKeepsSaved('aliexpress_product_id', fn (string $id, ?float $margin) => $import->importAliExpressProduct($id, $margin));

        \App\Models\SiteSetting::setValue('aliexpress_default_profit_margin', 10, 'aliexpress');
        $this->assertEqualsWithDelta(13.20, (float) $import->importAliExpressProduct('NEW3')->fresh()->price, 0.001, 'the default saved in Settings');
        $this->assertEqualsWithDelta(12.00, (float) $import->importAliExpressProduct('NEW4', 0)->fresh()->price, 0.001, 'a chosen 0 wins over it');
    }

    public function test_alibaba(): void
    {
        $this->existing('alibaba_product_id');
        $auth = $this->createMock(\Alibaba\Services\AlibabaAuthService::class);
        $auth->method('getConfiguration')->willReturn(['default_profit_margin' => 25, 'default_stock' => 5]);
        $ali = $this->createMock(\Alibaba\Services\AlibabaService::class);
        $ali->method('getProductDetail')->willReturnCallback(fn ($id) => ['product_id' => $id, 'title' => "Lamp {$id} for desks", 'price' => 12.00]);
        $this->app->instance(\Alibaba\Services\AlibabaAuthService::class, $auth);
        $this->app->instance(\Alibaba\Services\AlibabaService::class, $ali);
        $this->app->forgetInstance(\Alibaba\Services\AlibabaImportService::class);
        $import = $this->app->make(\Alibaba\Services\AlibabaImportService::class);

        $this->assertEqualsWithDelta(12.00, (float) $import->importProduct('OLD1')->price, 0.001);
        $this->assertEqualsWithDelta(15.00, (float) $import->importProduct('NEW1')->price, 0.001);
        $this->assertEqualsWithDelta(18.00, (float) $import->importProduct('OLD1', 50)->price, 0.001, 'a chosen margin wins');
        $this->assertZeroKeepsSaved('alibaba_product_id', fn (string $id, ?float $margin) => $import->importProduct($id, $margin));
    }

    public function test_amazon_importers(): void
    {
        $this->existing('amazon_asin');
        Product::where('amazon_asin', 'OLD1')->update(['amazon_asin' => 'B0MARKUP01', 'sync_markup_type' => 'fixed', 'sync_markup_value' => -1]);
        $dataset = $this->app->make(\Amazon\Services\AmazonDatasetImportService::class);
        $persist = new \ReflectionMethod($dataset, 'persistProduct');
        $viaDataset = fn (string $asin, array $options) => $persist->invoke($dataset, [
            'asin' => $asin, 'title' => "Lamp {$asin} for desks", 'price' => 12.00,
            'variants' => [['id' => 'v1', 'asin' => $asin, 'title' => 'Default Title', 'price' => 12.00, 'stock' => 3]],
        ], $options, ['default_stock' => 5, 'default_status' => 'published', 'affiliate_tag' => ''])->fresh('variants');

        $old = $viaDataset('B0MARKUP01', []);
        $this->assertEqualsWithDelta(11.00, (float) $old->price, 0.001);
        $this->assertEqualsWithDelta(11.00, (float) $old->variants->first()->price, 0.001);
        $this->assertSame('fixed', $old->sync_markup_type);
        $this->assertEqualsWithDelta(-1, (float) $old->sync_markup_value, 0.001);
        $this->assertEqualsWithDelta(12.00, (float) $viaDataset('B0MARKUP02', [])->price, 0.001, 'a new product without a margin sells at cost');

        $again = $this->app->make(\Amazon\Services\AmazonImportService::class)
            ->persistNormalizedProduct(['asin' => 'B0MARKUP01', 'title' => 'Lamp for desks', 'price' => 20.00,
                'variants' => [['id' => 'v1', 'asin' => 'B0MARKUP01', 'title' => 'Default Title', 'price' => 20.00, 'stock' => 3, 'available' => true]]], 'B0MARKUP01');
        $this->assertEqualsWithDelta(19.00, (float) $again->fresh()->price, 0.001);
        $this->assertEqualsWithDelta(15.00, (float) $viaDataset('B0MARKUP01', ['markup_type' => 'fixed', 'fixed_markup_amount' => 3])->price, 0.001, 'a chosen margin wins');
    }

    public function test_reprice_command_leaves_a_saved_markup_alone(): void
    {
        $this->existing('cj_product_id');
        (new Product())->forceFill(['name' => 'Unset', 'slug' => 'unset', 'price' => 10, 'cost_per_item' => 10, 'status' => 'published'])->save();

        $this->artisan('products:reprice-below-cost', ['--apply' => true])->assertSuccessful();
        $this->assertEqualsWithDelta(10, (float) Product::where('slug', 'desk-lamp')->value('price'), 0.001);
        $this->assertEqualsWithDelta(12, (float) Product::where('slug', 'unset')->value('price'), 0.001);

        $this->artisan('products:reprice-below-cost', ['--apply' => true, '--include-saved-markup' => true])->assertSuccessful();
        $this->assertEqualsWithDelta(12, (float) Product::where('slug', 'desk-lamp')->value('price'), 0.001);
    }
}
