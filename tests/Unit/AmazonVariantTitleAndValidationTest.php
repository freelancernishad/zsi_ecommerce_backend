<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\AmazonCatalogAuditService;
use App\Services\AmazonVariantTitleResolver;
use Illuminate\Support\Collection;
use Tests\TestCase;

class AmazonVariantTitleAndValidationTest extends TestCase
{
    private AmazonVariantTitleResolver $resolver;
    private AmazonCatalogAuditService $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new AmazonVariantTitleResolver();
        $this->audit = new AmazonCatalogAuditService($this->resolver);
    }

    public function test_sony_wf_c510_yellow_replaces_conflicting_black_color(): void
    {
        $res = $this->resolver->resolve(
            null,
            'Sony WF-C510 Truly Wireless Bluetooth Earbud Headphones, Black',
            ['Yellow'],
            [['Black', 'White', 'Yellow']]
        );

        $this->assertStringContainsString('Yellow', $res['title']);
        $this->assertStringNotContainsString('Black', $res['title']);
        $this->assertTrue($res['replaced_conflict']);
    }

    public function test_beats_flex_flame_blue_replaces_black_and_does_not_duplicate_flex(): void
    {
        $res = $this->resolver->resolve(
            null,
            'Beats Flex Wireless Earbuds -12 Hours Listening Time, Magnetic - Black',
            ['Flame Blue', 'Flex'],
            [['Black', 'Flame Blue', 'Smoke Gray', 'Yuzu Yellow'], ['Flex', 'Flex & Power Adapter']]
        );

        $this->assertStringContainsString('Flame Blue', $res['title']);
        $this->assertStringNotContainsString('Black', $res['title']);
        $this->assertSame(1, substr_count(strtolower($res['title']), 'flex'));
    }

    public function test_amazon_basics_usb_c_replaces_35mm_jack_without_duplicating_black(): void
    {
        $res = $this->resolver->resolve(
            null,
            'Amazon Basics Wired Earbuds with Microphone, In-Ear Headphones, 3.5mm Jack, High Definition Sound, Black',
            ['USB-C', 'Black'],
            [['3.5mm Jack', 'USB-C'], ['Black', 'White']]
        );

        $this->assertStringContainsString('USB-C', $res['title']);
        $this->assertStringNotContainsString('3.5mm Jack', $res['title']);
        $this->assertSame(1, substr_count(strtolower($res['title']), 'black'));
    }

    public function test_title_with_no_color_appends_selected_color_cleanly(): void
    {
        $res = $this->resolver->resolve(
            null,
            'Soundcore V20i by Anker Open Ear Earbuds, Open Ear Headphones True Wireless',
            ['Blue'],
            [['Black', 'Blue', 'White']]
        );

        $this->assertSame(
            'Soundcore V20i by Anker Open Ear Earbuds, Open Ear Headphones True Wireless - Blue',
            $res['title']
        );
        $this->assertSame('fallback', $res['source']);
    }

    public function test_preserves_distinct_asin_fetched_variant_title(): void
    {
        $res = $this->resolver->resolve(
            'Sony WF-C510 Truly Wireless Bluetooth Earbud Headphones, Yellow',
            'Sony WF-C510 Truly Wireless Bluetooth Earbud Headphones, Black',
            ['Yellow'],
            [['Black', 'White', 'Yellow']]
        );

        $this->assertSame('Sony WF-C510 Truly Wireless Bluetooth Earbud Headphones, Yellow', $res['title']);
        $this->assertSame('asin', $res['source']);
    }

    public function test_post_sync_validation_flags_blank_image_missing_amazon_tag_and_specs_color_mismatch(): void
    {
        $product = new Product([
            'name' => 'MOZOTER Mini Wireless Earbuds Bluetooth 5.3',
            'sku' => 'AMZ-B0D9BC74WH',
            'price' => 8.99,
            'cost_per_item' => 9.99,
            'is_amazon_product' => false,
            'import_source' => null,
            'description' => '<table><tbody><tr><th>Color</th><td>Black</td></tr></tbody></table>',
        ]);
        $product->id = 9999;

        $orangeVariant = new ProductVariant([
            'combination_label' => 'Orange',
            'title' => 'MOZOTER Mini Wireless Earbuds Bluetooth 5.3 - Orange',
            'color' => 'Orange',
            'image' => '',
            'price' => 8.99,
            'amazon_asin' => 'B0TESTORNG',
            'sku' => 'AMZ-B0TESTORNG',
        ]);
        $orangeVariant->id = 8888;

        $product->setRelation('variants', new Collection([$orangeVariant]));
        $product->setRelation('images', new Collection([]));

        $validation = $this->audit->validateProduct($product);
        $this->assertFalse($validation['valid']);

        $codes = array_column($validation['issues'], 'code');
        $this->assertContains('missing_amazon_tag', $codes);
        $this->assertContains('negative_margin', $codes);
        $this->assertContains('variant_validation_issues', $codes);

        $varIssueBlock = collect($validation['issues'])->firstWhere('code', 'variant_validation_issues');
        $vIssues = $varIssueBlock['variants'][0]['issues'];
        $this->assertContains('blank_image', $vIssues);
        $this->assertTrue(
            collect($vIssues)->contains(fn($i) => str_starts_with($i, 'specs_color_mismatch:'))
        );
    }

    public function test_post_sync_validation_flags_sony_pink_different_model_outlier(): void
    {
        $product = new Product([
            'name' => 'Sony MDREX15LP in-Ear Earbud Headphones, Black, Model Number: MDREX15LP/B',
            'sku' => 'AMZ-B00Q6P4CMA',
            'price' => 8.99,
            'cost_per_item' => 8.99,
            'is_amazon_product' => true,
            'import_source' => 'amazon',
        ]);
        $product->id = 3677;

        $blackAux = new ProductVariant([
            'combination_label' => 'Black / 3.5mm Aux, No Mic',
            'title' => 'Sony MDREX15LP in-Ear Earbud Headphones, Black',
            'color' => 'Black / 3.5mm Aux, No Mic',
            'image' => 'https://example.com/black.jpg',
            'price' => 8.99,
            'sku' => 'AMZ-B00Q6P4CMA',
            'amazon_asin' => 'B00Q6P4CMA',
        ]);
        $blackAux->id = 1;

        $pinkUsbc = new ProductVariant([
            'combination_label' => 'Pink / USB-C, Mic',
            'title' => 'Sony IER-EX15C USB-C Wired Earbuds, Pink',
            'color' => 'Pink / USB-C, Mic',
            'image' => 'https://example.com/pink.jpg',
            'price' => 17.00,
            'sku' => 'AMZ-B0FML44M42',
            'amazon_asin' => 'B0FML44M42',
        ]);
        $pinkUsbc->id = 2;

        $product->setRelation('variants', new Collection([$blackAux, $pinkUsbc]));
        $product->setRelation('images', new Collection([]));

        $validation = $this->audit->validateProduct($product);
        $varIssueBlock = collect($validation['issues'])->firstWhere('code', 'variant_validation_issues');
        $pinkEntry = collect($varIssueBlock['variants'])->firstWhere('variant_id', 2);

        $this->assertNotNull($pinkEntry);
        $this->assertContains('possible_different_model_connector_outlier', $pinkEntry['issues']);
        $this->assertTrue(
            collect($pinkEntry['issues'])->contains(fn($i) => str_starts_with($i, 'possible_different_model:'))
        );
    }
}
