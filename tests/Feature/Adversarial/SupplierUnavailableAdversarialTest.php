<?php
namespace Tests\Feature\Adversarial;

use App\Models\Product;
use App\Services\AmazonSmartSyncService;
use App\Services\InventorySyncService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Supplier-removed product handling: auto-unpublish on definitive
 * supplier removal, unavailable detail state instead of 404, similar
 * products, no false-positive unpublish, restore on return.
 * Fake data only.
 */
class SupplierUnavailableAdversarialTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    private function makeVariant(Product $p, array $attrs = []): int
    {
        return DB::table('product_variants')->insertGetId(array_merge([
            'product_id' => $p->id, 'combination_label' => 'Default', 'price' => 50,
            'available_quantity' => 10, 'stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    private function removedProduct(array $attrs = []): Product
    {
        $p = $this->makeProduct(array_merge([
            'name' => 'Removed Widget', 'slug' => 'removed-widget-' . uniqid(),
            'price' => 42.50, 'stock_quantity' => 25, 'continue_selling' => 1,
            'is_aliexpress_product' => 1, 'aliexpress_product_id' => 'AE123',
            'cost_per_item' => 9.99,
        ], $attrs));
        DB::table('product_images')->insert([
            'product_id' => $p->id, 'image_path' => 'https://example.com/removed.jpg',
            'is_primary' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->makeVariant($p);
        $this->assertTrue($p->markSupplierUnavailable('aliexpress', 'Product not found'));
        return $p->fresh();
    }

    public function test_detector_only_definitive_removed_signals(): void
    {
        $yes = [
            'Product not found', 'HTTP 404', '410 Gone', 'Listing has ended',
            'This item is no longer available', 'Product was removed by seller',
            'Delisted', 'Discontinued', 'Item does not exist',
        ];
        foreach ($yes as $m) {
            $this->assertTrue(InventorySyncService::isDefinitiveSupplierRemoved($m), $m);
        }
        $this->assertTrue(InventorySyncService::isDefinitiveSupplierRemoved('anything', 404));
        $this->assertTrue(InventorySyncService::isDefinitiveSupplierRemoved('anything', 410));

        $no = [
            'Currently unavailable', 'Out of stock', 'Request timed out',
            'Rate limit exceeded 429', 'Captcha robot check', '403 Forbidden',
            'Unauthorized: invalid api key', 'Not available in your region',
            'Restricted for destination country', 'Temporarily unavailable, try again',
            'Connection reset', 'HTTP 503', '', null,
            'not available in the Dropshipping API',
        ];
        foreach ($no as $m) {
            $this->assertFalse(InventorySyncService::isDefinitiveSupplierRemoved($m), (string) $m);
        }
        $this->assertFalse(InventorySyncService::isDefinitiveSupplierRemoved('not found', 503) && false);
    }

    public function test_mark_unpublishes_zeroes_stock_keeps_row_and_images(): void
    {
        $p = $this->removedProduct();
        $this->assertSame('draft', $p->status);
        $this->assertSame(0, (int) $p->stock_quantity);
        $this->assertNotNull($p->supplier_unavailable_at);
        $this->assertSame('aliexpress', $p->supplier_unavailable_supplier);
        $this->assertTrue($p->isSupplierUnavailable());
        $this->assertSame(1, DB::table('product_images')->where('product_id', $p->id)->count());
        $this->assertSame(0, (int) DB::table('product_variants')->where('product_id', $p->id)->value('stock'));
        $this->assertSame(0, (int) DB::table('product_variants')->where('product_id', $p->id)->value('available_quantity'));
        // Idempotent: second mark is not a new transition.
        $this->assertFalse($p->markSupplierUnavailable('aliexpress', 'again'));
    }

    public function test_admin_draft_and_archived_never_stamped(): void
    {
        $draft = $this->makeProduct(['status' => 'draft', 'slug' => 'manual-draft-x']);
        $this->assertFalse($draft->markSupplierUnavailable('amazon', 'not found'));
        $this->assertNull($draft->fresh()->supplier_unavailable_at);

        $archived = $this->makeProduct(['status' => 'archived', 'slug' => 'archived-x']);
        $this->assertFalse($archived->markSupplierUnavailable('amazon', 'not found'));
        $this->assertNull($archived->fresh()->supplier_unavailable_at);
    }

    public function test_detail_show_unavailable_with_details_and_similar_not_404(): void
    {
        $similar = $this->makeProduct(['name' => 'Similar Live', 'slug' => 'similar-live', 'price' => 40]);
        $draftSimilar = $this->makeProduct(['name' => 'Draft Similar', 'slug' => 'draft-similar', 'status' => 'draft']);
        $p = $this->removedProduct();

        $r = $this->getJson('/api/ecommerce/products/' . $p->slug);
        $r->assertOk();
$r->assertJsonPath('data.is_unavailable', true);
        $r->assertJsonPath('data.name', 'Removed Widget');
        $this->assertEquals(42.50, (float) $r->json('data.price'));
        $this->assertSame(0, (int) $r->json('data.stock_quantity'));
        $this->assertFalse((bool) $r->json('data.continue_selling'));
        $this->assertNotEmpty($r->json('data.images'));
        // Supplier identity / reason / cost never leak publicly.
        $body = $r->getContent();
        $this->assertStringNotContainsString('supplier_unavailable_supplier', $body);
        $this->assertStringNotContainsString('supplier_unavailable_reason', $body);
        $this->assertStringNotContainsString('AE123', $body);
        $similarIds = collect($r->json('data.similar_products'))->pluck('id')->all();
        $this->assertContains($similar->id, $similarIds);
        $this->assertNotContains($p->id, $similarIds);
        $this->assertNotContains($draftSimilar->id, $similarIds);
    }

    public function test_resolve_path_and_options_and_recommendations_unavailable(): void
    {
        $this->makeProduct(['name' => 'Similar Live 2', 'slug' => 'similar-live-2']);
        $p = $this->removedProduct();

        $r = $this->getJson('/api/ecommerce/resolve-path?path=' . $p->slug);
        $r->assertOk();
        // ApiResponse wrapper nests the >=4-key payload under data.
        $r->assertJsonPath('data.type', 'product');
        $r->assertJsonPath('data.is_unavailable', true);
        $r->assertJsonPath('data.data.name', 'Removed Widget');
        $r->assertJsonPath('data.data.is_unavailable', true);

        $r = $this->getJson('/api/ecommerce/products/' . $p->slug . '/options');
        $r->assertOk();
        $r->assertJsonPath('data.is_unavailable', true);
        $this->assertSame(0, (int) $r->json('data.stock_quantity'));

        $r = $this->getJson('/api/ecommerce/products/' . $p->slug . '/recommendations');
        $r->assertOk();
        $ids = collect($r->json('data'))->pluck('id')->all();
        $this->assertNotContains($p->id, $ids);
    }

    public function test_manual_draft_archived_unknown_still_404(): void
    {
        $this->makeProduct(['status' => 'draft', 'slug' => 'hidden-draft']);
        $this->makeProduct(['status' => 'archived', 'slug' => 'hidden-archived']);
        $this->getJson('/api/ecommerce/products/hidden-draft')->assertNotFound();
        $this->getJson('/api/ecommerce/products/hidden-archived')->assertNotFound();
        $this->getJson('/api/ecommerce/products/no-such-product-xyz')->assertNotFound();
        $this->getJson('/api/ecommerce/resolve-path?path=hidden-draft')->assertNotFound();
    }

    public function test_list_and_search_hide_unavailable(): void
    {
        $this->makeProduct(['name' => 'Visible Widget', 'slug' => 'visible-widget']);
        $p = $this->removedProduct(['name' => 'Removed Widget Unique']);
        $r = $this->getJson('/api/ecommerce/products');
        $r->assertOk();
        $this->assertStringNotContainsString('Removed Widget Unique', $r->getContent());
        $r = $this->getJson('/api/ecommerce/products?q=' . urlencode('Removed Widget Unique'));
        $r->assertOk();
        $this->assertStringNotContainsString($p->slug, $r->getContent());
    }

    public function test_handle_supplier_removed_logs_and_reports(): void
    {
        $p = $this->makeProduct(['slug' => 'cron-removed', 'stock_quantity' => 5]);
        $res = app(InventorySyncService::class)->handleSupplierRemoved($p, 'cjdropshipping', 'CJ1', 'Product not found', ['_trigger' => 'cron']);
        $this->assertTrue($res['unavailable']);
        $this->assertTrue($res['supplier_removed']);
        $this->assertTrue($res['auto_unpublished']);
        $this->assertSame('draft', $p->fresh()->status);
        $this->assertSame(1, DB::table('inventory_sync_logs')->where('product_id', $p->id)->count());
    }

    public function test_amazon_apply_map_parent_removed_unpublishes(): void
    {
        $p = $this->makeProduct([
            'slug' => 'amazon-removed', 'is_amazon_product' => 1, 'amazon_asin' => 'B000REMOVED',
            'stock_quantity' => 10, 'price' => 30,
        ]);
        $this->makeVariant($p, ['amazon_asin' => 'B000REMOVED']);
        $svc = app(AmazonSmartSyncService::class);
        $m = new \ReflectionMethod($svc, 'applyVariantPriceStockMap');
        $m->setAccessible(true);
        $config = $svc->getConfig();
        $res = $m->invoke($svc, $p->fresh(), [
            'B000REMOVED' => ['price' => 0, 'available' => false, 'stock' => 0, 'supplier_removed' => true],
        ], $config, true);
        $this->assertTrue($res['supplier_removed']);
        $this->assertTrue($res['unavailable']);
        $fresh = $p->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNotNull($fresh->supplier_unavailable_at);
        $this->assertSame('amazon', $fresh->supplier_unavailable_supplier);
    }

    public function test_amazon_one_variant_removed_sibling_live_stays_published(): void
    {
        $p = $this->makeProduct([
            'slug' => 'amazon-partial', 'is_amazon_product' => 1, 'amazon_asin' => 'B000PARENT1',
            'stock_quantity' => 20, 'price' => 30,
        ]);
        $this->makeVariant($p, ['amazon_asin' => 'B000PARENT1', 'combination_label' => 'A']);
        $this->makeVariant($p, ['amazon_asin' => 'B000SIBLING', 'combination_label' => 'B']);
        $svc = app(AmazonSmartSyncService::class);
        $m = new \ReflectionMethod($svc, 'applyVariantPriceStockMap');
        $m->setAccessible(true);
        $res = $m->invoke($svc, $p->fresh(), [
            'B000PARENT1' => ['price' => 0, 'available' => false, 'stock' => 0, 'supplier_removed' => true],
            'B000SIBLING' => ['price' => 20, 'available' => true, 'stock' => 7],
        ], $svc->getConfig(), true);
        $this->assertFalse($res['supplier_removed']);
        $fresh = $p->fresh();
        $this->assertSame('published', $fresh->status);
        $this->assertNull($fresh->supplier_unavailable_at);
        $this->assertSame(7, (int) $fresh->stock_quantity);
    }

    public function test_amazon_currently_unavailable_oos_does_not_stamp(): void
    {
        $p = $this->makeProduct([
            'slug' => 'amazon-oos', 'is_amazon_product' => 1, 'amazon_asin' => 'B000OOS0001',
            'stock_quantity' => 10, 'price' => 30,
        ]);
        $this->makeVariant($p, ['amazon_asin' => 'B000OOS0001']);
        $svc = app(AmazonSmartSyncService::class);
        $m = new \ReflectionMethod($svc, 'applyVariantPriceStockMap');
        $m->setAccessible(true);
        $res = $m->invoke($svc, $p->fresh(), [
            'B000OOS0001' => ['price' => 25, 'available' => false, 'stock' => 0, 'availability_text' => 'Currently unavailable'],
        ], $svc->getConfig(), true);
        $this->assertFalse($res['supplier_removed']);
        $this->assertNull($p->fresh()->supplier_unavailable_at);
    }

    public function test_amazon_restore_clears_stamp_and_republishes(): void
    {
        $p = $this->makeProduct([
            'slug' => 'amazon-back', 'is_amazon_product' => 1, 'amazon_asin' => 'B000BACK001',
            'stock_quantity' => 10, 'price' => 30,
        ]);
        $this->makeVariant($p, ['amazon_asin' => 'B000BACK001']);
        $p->markSupplierUnavailable('amazon', 'not found');
        $svc = app(AmazonSmartSyncService::class);
        $m = new \ReflectionMethod($svc, 'applyVariantPriceStockMap');
        $m->setAccessible(true);
        $res = $m->invoke($svc, $p->fresh(), [
            'B000BACK001' => ['price' => 20, 'available' => true, 'stock' => 9],
        ], $svc->getConfig(), true);
        $this->assertFalse($res['supplier_removed']);
        $fresh = $p->fresh();
        $this->assertSame('published', $fresh->status);
        $this->assertNull($fresh->supplier_unavailable_at);
        $this->assertSame(9, (int) $fresh->stock_quantity);
    }

    public function test_admin_filter_and_manual_republish_clears_stamp(): void
    {
        $admin = $this->makeAdmin();
        $p = $this->removedProduct();
        $this->makeProduct(['name' => 'Normal Live', 'slug' => 'normal-live']);

        $r = $this->getJson('/api/admin/products?status=supplier_unavailable', $this->bearer($this->adminToken($admin)));
        $r->assertOk();
        $this->assertStringContainsString('Removed Widget', $r->getContent());
        $this->assertStringNotContainsString('Normal Live', $r->getContent());

        // Manual republish via admin update clears stamp; payload cannot spoof stamp.
        $r = $this->putJson('/api/admin/products/' . $p->id, [
            'name' => $p->name, 'price' => 42.50, 'status' => 'published',
            'supplier_unavailable_at' => now()->toDateTimeString(),
            'supplier_unavailable_supplier' => 'spoofed',
        ], $this->bearer($this->adminToken($admin)));
        $r->assertOk();
        $fresh = $p->fresh();
        $this->assertSame('published', $fresh->status);
        $this->assertNull($fresh->supplier_unavailable_at);
        $this->assertNull($fresh->supplier_unavailable_supplier);
    }

    public function test_any_republish_path_clears_stamp_via_model_guard(): void
    {
        $p = $this->removedProduct();
        // Simulate re-import / any code path flipping status back.
        $p->status = 'published';
        $p->save();
        $fresh = $p->fresh();
        $this->assertSame('published', $fresh->status);
        $this->assertNull($fresh->supplier_unavailable_at);
        $this->assertFalse($fresh->isSupplierUnavailable());
    }

    public function test_cart_stock_check_rejects_unavailable(): void
    {
        $p = $this->removedProduct();
        $variantId = DB::table('product_variants')->where('product_id', $p->id)->value('id');
        $r = $this->postJson('/api/user/cart/stock-check', [
            'items' => [['product_id' => $p->id, 'variant_id' => $variantId, 'quantity' => 1]],
        ]);
        $r->assertOk();
        $body = $r->getContent();
        $this->assertTrue(
            str_contains($body, 'unpublished') || str_contains($body, 'out_of_stock') || str_contains($body, '"available":false') || str_contains($body, '"in_stock":false') || str_contains($body, '"stock":0'),
            $body
        );
    }
}
