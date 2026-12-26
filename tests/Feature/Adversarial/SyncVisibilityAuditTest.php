<?php

namespace Tests\Feature\Adversarial;

use Alibaba\Services\AlibabaAuthService;
use Alibaba\Services\AlibabaInventoryService;
use Alibaba\Services\AlibabaService;
use App\Models\Product;
use App\Services\AmazonSmartSyncService;
use App\Services\InventorySyncService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\Services\WalmartInventoryService;

/** Audit issue 27: a supplier sync only publishes a product that a sync has hidden. */
class SyncVisibilityAuditTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    public static function engines(): array
    {
        return ['cj' => ['cj'], 'aliexpress' => ['aliexpress'], 'amazon' => ['amazon'], 'amazon map' => ['amazon-map'], 'walmart' => ['walmart'], 'alibaba' => ['alibaba']];
    }

    /** The Alibaba sync has no "hide when sold out" setting. */
    public static function hidingEngines(): array
    {
        return array_diff_key(self::engines(), ['alibaba' => true]);
    }

    private function product(string $status = 'published', array $attrs = []): Product
    {
        return $this->makeProduct($attrs + [
            'status' => $status, 'price' => 15, 'original_price' => 15, 'cost_per_item' => 10, 'stock_quantity' => 5,
            'sync_markup_type' => 'percentage', 'sync_markup_value' => 50, 'amazon_asin' => 'B0SINGLE01', 'walmart_item_id' => 'W1',
            'alibaba_product_id' => 'A1', 'is_alibaba_product' => true,
        ]);
    }

    /** One sync that hides sold-out products and publishes them when they are back. Give a model to sync a copy loaded earlier. */
    private function sync(string $engine, Product $product, int $stock, bool $reload = true): Product
    {
        $product = $reload ? Product::with('variants')->findOrFail($product->id) : $product;
        $actions = ['stock_out_action' => 'unpublish_product', 'auto_restock_enabled' => true, 'auto_restock' => true];
        if ($engine === 'amazon' || $engine === 'amazon-map') {
            $service = app(AmazonSmartSyncService::class);
            $config = array_merge($service->getConfig(), $actions, ['sync_variant_stock' => true]);
            $engine === 'amazon'
                ? (new ReflectionMethod($service, 'applyProductUpdate'))->invoke($service, $product, ['price' => 10, 'stock' => $stock, 'variants' => []], $config, 'keepa')
                : (new ReflectionMethod($service, 'applyVariantPriceStockMap'))->invoke($service, $product, ['B0SINGLE01' => ['price' => 10, 'stock' => $stock, 'available' => $stock > 0]], $config, true);
        } elseif ($engine === 'walmart') {
            $service = app(WalmartInventoryService::class);
            (new ReflectionMethod($service, 'applyProductSyncChanges'))
                ->invoke($service, $product, new WalmartProductDTO('W1', 'Item', price: 10.0, availability: $stock > 0, stock: $stock), $actions, []);
        } elseif ($engine === 'alibaba') {
            $api = $this->createStub(AlibabaService::class);
            $api->method('getLivePriceAndStock')->willReturn(['price' => 10, 'stock' => $stock, 'variants' => []]);
            $auth = $this->createStub(AlibabaAuthService::class);
            $auth->method('getConfiguration')->willReturn(['default_profit_margin' => 20]);
            $this->assertSame('success', (new AlibabaInventoryService($api, $auth))->syncProduct($product)['status']);
        } else {
            $service = app(InventorySyncService::class);
            (new ReflectionMethod($service, 'applyStockAndPriceChanges'))->invoke($service, $product, ['cost_price' => 10, 'sellPrice' => 10, 'stock' => $stock],
                $engine === 'cj' ? 'cjdropshipping' : $engine, 'S1', array_merge($service->getConfig(), $actions));
        }

        return $product->fresh();
    }

    private function adminSaves(Product $product, array $data): void
    {
        $this->putJson('/api/admin/products/' . $product->id, $data + ['name' => $product->name, 'price' => 15], $this->bearer($this->adminToken($this->makeAdmin())))->assertOk();
    }

    #[DataProvider('engines')]
    public function test_27_a_product_the_admin_hid_stays_hidden(string $engine): void
    {
        foreach (['draft', 'archived'] as $status) {
            $product = $this->sync($engine, $this->product($status), 5);
            $this->assertSame([$status, 5], [$product->status, (int) $product->stock_quantity]);
            // Sold out and back again changes nothing either.
            $this->assertSame($status, $this->sync($engine, $product, 0)->status);
            $this->assertSame($status, $this->sync($engine, $product, 5)->status);
        }
    }

    #[DataProvider('hidingEngines')]
    public function test_27_a_product_the_sync_hid_comes_back_with_its_stock(string $engine): void
    {
        $product = $this->sync($engine, $this->product(), 0);
        $this->assertSame('draft', $product->status);
        $this->assertNotNull($product->sync_hidden_at);
        $this->assertSame('draft', $this->sync($engine, $product, 0)->status);

        $product = $this->sync($engine, $product, 5);
        $this->assertSame('published', $product->status);
        $this->assertNull($product->sync_hidden_at);
    }

    #[DataProvider('engines')]
    public function test_27_a_product_the_supplier_removed_comes_back_unless_the_admin_archived_it(string $engine): void
    {
        $product = $this->product();
        $product->markSupplierUnavailable('test', 'gone');
        $this->assertSame('published', $this->sync($engine, $product, 5)->status);

        // Archived, later moved back to draft: the old supplier stamp must not publish it.
        $product = $this->product();
        $product->markSupplierUnavailable('test', 'gone');
        $this->adminSaves($product, ['status' => 'archived']);
        $this->assertNull($product->fresh()->supplier_unavailable_at);
        $this->assertSame('archived', $this->sync($engine, $product, 5)->status);
        $this->adminSaves($product, ['status' => 'draft']);
        $this->assertSame('draft', $this->sync($engine, $product, 5)->status);
    }

    #[DataProvider('engines')]
    public function test_27_an_admin_who_hides_the_product_while_the_sync_runs_wins(string $engine): void
    {
        foreach (['draft', 'archived'] as $status) {
            foreach ([0, 5] as $stock) {
                $product = $this->product();
                $loadedBySync = Product::with('variants')->findOrFail($product->id);
                $this->adminSaves($product, ['status' => $status]);
                $this->assertSame($status, $this->sync($engine, $loadedBySync, $stock, false)->status);
                $this->assertSame($status, $this->sync($engine, $product, 5)->status);
            }
        }
    }

    public function test_27_save_to_draft_keeps_a_product_offline_that_the_sync_had_hidden(): void
    {
        $removed = $this->product();
        $removed->markSupplierUnavailable('test', 'gone');
        foreach ([$this->sync('cj', $this->product(), 0), $removed] as $product) {
            $this->adminSaves($product, ['status' => 'draft', 'keep_offline' => '1']);
            $this->assertSame('draft', $this->sync('cj', $product, 5)->status);
        }
        // Editing something else ("Update Product") is no such decision.
        $product = $this->sync('cj', $this->product(), 0);
        $this->adminSaves($product, ['status' => 'draft']);
        $this->assertSame('published', $this->sync('cj', $product, 5)->status);
    }

    public function test_27_bulk_draft_keeps_the_product_offline_and_the_payload_cannot_set_the_stamp(): void
    {
        $token = $this->bearer($this->adminToken($this->makeAdmin()));
        $hidden = $this->sync('cj', $this->product(), 0);
        $this->postJson('/api/admin/products/bulk-status', ['product_ids' => [$hidden->id], 'status' => 'draft'], $token)->assertOk();
        $this->assertSame('draft', $this->sync('cj', $hidden, 5)->status);

        $draft = $this->product('draft');
        $this->adminSaves($draft, ['status' => 'draft', 'sync_hidden_at' => now()->toDateTimeString()]);
        $this->assertNull($draft->fresh()->sync_hidden_at);
    }

    public function test_27_amazon_does_not_publish_a_removed_product_without_a_live_answer(): void
    {
        $product = $this->product();
        foreach (['B0SINGLE01', 'B0OPTION02'] as $asin) {
            DB::table('product_variants')->insert(['product_id' => $product->id, 'combination_label' => $asin, 'amazon_asin' => $asin,
                'price' => 15, 'available_quantity' => 5, 'stock' => 5, 'created_at' => now(), 'updated_at' => now()]);
        }
        $product->markSupplierUnavailable('amazon', 'gone');
        $service = app(AmazonSmartSyncService::class);
        (new ReflectionMethod($service, 'applyVariantPriceStockMap'))->invoke($service, Product::with('variants')->findOrFail($product->id),
            ['B0OPTION02' => ['price' => 0, 'stock' => 0, 'available' => false, 'supplier_removed' => true]], $service->getConfig(), true);

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertNotNull($product->fresh()->supplier_unavailable_at);
    }

    /** Audit issue 28: no supplier is asked, and no visitor can change or read a hidden product. */
    public function test_28_a_visitor_cannot_sync_a_hidden_product(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $flags = ['is_alibaba_product' => false];
        $suppliers = [
            ['is_amazon_product' => true, 'amazon_synced_at' => null],
            ['is_cj_product' => true, 'cj_product_id' => 'C1'],
            ['is_aliexpress_product' => true, 'aliexpress_product_id' => 'E1'],
            ['is_walmart_product' => true],
            ['is_alibaba_product' => true],
        ];
        $headers = $this->bearer($this->userToken($this->makeUser()));
        foreach ($suppliers as $supplier) {
            foreach (['draft', 'archived'] as $status) {
                $product = $this->product($status, $supplier + $flags + ['name' => 'Secret Hidden Item']);
                $before = $product->fresh()->getAttributes();

                // The unused public address is gone.
                $this->postJson('/api/amazon-sync/jit-check', ['product_id' => $product->id])->assertNotFound();
                $this->postJson("/api/ecommerce/products/{$product->id}/view-sync")->assertNotFound();
                foreach (['cart', 'checkout'] as $trigger) {
                    $this->assertSame('not_published', app(InventorySyncService::class)->jitSyncProduct($product->id, $trigger)['reason']);
                }
                $answers = [
                    $this->postJson('/api/user/orders/place-order', $this->guestAddress() + ['payment_method' => 'cod', 'shipping_method' => 'Free Shipping', 'items' => [['product_id' => $product->id, 'quantity' => 1]]]),
                    $this->postJson('/api/user/cart/stock-check', ['items' => [['product_id' => $product->id, 'quantity' => 1]]]),
                    $this->postJson('/api/user/cart/add', ['product_id' => $product->id, 'quantity' => 1], $headers),
                ];
                $this->assertSame([422, 200, 422], array_map(fn ($answer) => $answer->status(), $answers));
                foreach ($answers as $answer) {
                    $this->assertStringNotContainsString('Secret Hidden Item', $answer->getContent());
                }
                $this->assertSame($before, $product->fresh()->getAttributes());
            }
        }
        $this->assertSame('not_published', app(AmazonSmartSyncService::class)->jitSyncProduct($this->product('draft', $suppliers[0] + $flags)->id)['reason']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
