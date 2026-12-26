<?php

namespace Tests\Feature;

use Amazon\Services\AmazonCustomScraperService;
use Amazon\Services\AmazonDatasetImportService;
use Amazon\Services\AmazonImportService;
use Amazon\Services\AmazonScraperService;
use App\Models\Category;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Services\AmazonSmartSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Amazon prices are saved without conversion, so a price in another currency is refused and names that currency. */
class AmazonForeignCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const ASIN = 'B0FOREIGN1';

    protected function setUp(): void
    {
        parent::setUp();
        Category::forceCreate(['name' => 'Test', 'slug' => 'test']);
    }

    private function item(array $extra = []): array
    {
        return $extra + ['asin' => self::ASIN, 'title' => 'Lamp for desks', 'price' => 10.00, 'variants' => [
            ['id' => 'v1', 'asin' => self::ASIN, 'title' => 'Default Title', 'price' => 10.00, 'stock' => 3, 'available' => true],
        ]];
    }

    private function assertRefused(string $currency, callable $import): void
    {
        $before = Product::all()->toArray();
        $message = null;
        try {
            $import();
        } catch (\Exception $e) {
            $message = $e->getMessage();
            $this->assertSame(422, $e->getCode(), $message);
        }
        $this->assertStringContainsString("price is in {$currency}, but your store sells in", (string) $message);
        $this->assertEquals($before, Product::all()->toArray(), 'nothing may be saved or changed');
    }

    private function dataset(array $item): Product
    {
        $service = $this->app->make(AmazonDatasetImportService::class);

        return (new \ReflectionMethod($service, 'persistProduct'))
            ->invoke($service, $item, [], ['default_stock' => 5, 'default_status' => 'published', 'affiliate_tag' => '']);
    }

    /** The scraper API client, answering with $answer instead of calling the network. */
    private function scraperApi(array $answer): AmazonCustomScraperService
    {
        $api = $this->getMockBuilder(AmazonCustomScraperService::class)
            ->setConstructorArgs([$this->app->make(AmazonImportService::class)])
            ->onlyMethods(['requestGet', 'fetchPriceStock', 'fetchVariantGalleryImagesBatch'])->getMock();
        $api->method('requestGet')->willReturn($answer);
        $api->method('fetchPriceStock')->willReturn(['requested' => 1, 'chunks' => 1, 'results' => $answer['rows'] ?? [], 'chunk_errors' => []]);
        $api->method('fetchVariantGalleryImagesBatch')->willReturn([]);

        return $api;
    }

    public function test_link_import(): void
    {
        $scraper = $this->getMockBuilder(AmazonScraperService::class)->onlyMethods(['getProductDetail'])->getMock();
        $scraper->expects($this->once())->method('getProductDetail')->willReturn($this->item(['url' => 'https://www.amazon.co.jp/dp/' . self::ASIN]));
        $import = new AmazonImportService($scraper);

        // A foreign link is refused before the page is fetched; a short link only shows its site afterwards.
        $this->assertRefused('GBP', fn () => $import->importAmazonProduct('https://www.amazon.co.uk/dp/' . self::ASIN));
        $this->assertRefused('JPY', fn () => $import->importAmazonProduct('https://amzn.asia/d/' . self::ASIN));
    }

    public function test_every_importer_refuses_and_leaves_an_existing_product_alone(): void
    {
        $import = $this->app->make(AmazonImportService::class);
        $import->persistNormalizedProduct($this->item(['currency' => 'USD']), self::ASIN);
        $this->assertSame(1, Product::count());

        $this->assertRefused('GBP', fn () => $import->persistNormalizedProduct($this->item(['currency' => 'GBP', 'price' => 7]), self::ASIN));
        $this->assertRefused('EUR', fn () => $this->dataset($this->item(['currency' => 'eur', 'price' => 7])));
        $this->assertRefused('CAD', fn () => $this->dataset($this->item(['url' => 'https://www.amazon.ca/dp/' . self::ASIN])));
        $this->assertRefused('GBP', fn () => $this->scraperApi([])->importProduct(self::ASIN, ['country' => 'GB', 'status' => 'published'], $this->item()));
    }

    public function test_scraper_api_takes_the_currency_of_the_country_when_none_is_named(): void
    {
        $raw = ['asin' => self::ASIN, 'title' => 'Lamp for desks', 'pricing_summary' => ['current_price' => 3000]];

        $this->assertRefused('JPY', fn () => $this->scraperApi($raw)->importProduct(self::ASIN, ['country' => 'JP', 'status' => 'published']));
        $this->assertRefused('JPY', fn () => $this->scraperApi($raw)->fullResyncProduct(self::ASIN, options: ['country' => 'JP']));
        $this->assertSame('USD', $this->scraperApi([])->normalizeFullProduct($raw)['currency']);
        $this->assertSame('GBP', $this->scraperApi([])->normalizeFullProduct($raw + ['price' => ['currency' => '£']])['currency']);
    }

    public function test_bulk_price_sync(): void
    {
        $this->app->make(AmazonImportService::class)->persistNormalizedProduct($this->item(), self::ASIN);
        $row = ['asin' => self::ASIN, 'price' => ['current_price' => 7.00], 'pricing_summary' => ['current_price' => 7.00], 'is_in_stock' => true, 'has_buybox' => true];

        $this->assertRefused('GBP', fn () => $this->scraperApi(['rows' => [$row]])->bulkSyncPricesAndStock([self::ASIN], 'GB'));
        // One foreign row stops the run before the good row in front of it is saved.
        $foreign = ['asin' => 'B0FOREIGN2', 'price' => ['currency' => 'EUR']];
        $this->assertRefused('EUR', fn () => $this->scraperApi(['rows' => [$row, $foreign]])->bulkSyncPricesAndStock([self::ASIN], 'US'));

        $this->scraperApi(['rows' => [$row]])->bulkSyncPricesAndStock([self::ASIN], 'US');
        $this->assertEqualsWithDelta(7.00, (float) Product::first()->cost_per_item, 0.001);
    }

    public function test_a_store_in_pounds_takes_pounds_and_refuses_dollars(): void
    {
        SiteSetting::setValue('currency', 'GBP');
        $import = $this->app->make(AmazonImportService::class);

        $this->assertRefused('USD', fn () => $import->persistNormalizedProduct($this->item(), self::ASIN));
        $product = $import->persistNormalizedProduct($this->item(['url' => 'https://www.amazon.co.uk/dp/' . self::ASIN]), self::ASIN);
        $this->assertEqualsWithDelta(10.00, (float) $product->fresh()->cost_per_item, 0.001);
    }

    public function test_sync_never_reads_a_page_in_another_currency(): void
    {
        $sync = $this->app->make(AmazonSmartSyncService::class);
        $url = fn (string $existing) => (new \ReflectionMethod($sync, 'buildUsAmazonUrl'))->invoke($sync, self::ASIN, $existing, ['force_us_location' => false]);

        $this->assertStringStartsWith('https://www.amazon.com/', $url('https://www.amazon.co.uk/dp/' . self::ASIN));
        $this->assertSame('https://www.amazon.com/dp/X', $url('https://www.amazon.com/dp/X'));
    }
}
