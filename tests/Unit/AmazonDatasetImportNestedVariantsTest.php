<?php

namespace Tests\Unit;

use Amazon\Services\AmazonDatasetImportService;
use ReflectionMethod;
use Tests\TestCase;

class AmazonDatasetImportNestedVariantsTest extends TestCase
{
    private AmazonDatasetImportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new AmazonDatasetImportService();
    }

    private function invokeProtected(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod($this->service, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($this->service, $args);
    }

    public function test_b07y1nd3tb_all_nested_flavor_and_size_variants_parse_cleanly(): void
    {
        $rawRecord = [
            'asin' => 'B07Y1ND3TB',
            'title' => 'Blue Buffalo Health Bars Variety Pack Dog Biscuits, 16 oz, 3 ct',
            'brand' => 'Blue Buffalo',
            'final_price' => 14.89,
            'currency' => 'USD',
            'availability' => 'In Stock',
            'is_available' => true,
            'buybox_seller' => 'Amazon.com',
            'images' => ['https://m.media-amazon.com/images/I/main.jpg'],
            'variant_attributes' => [
                ['name' => 'Flavor Name', 'value' => 'Variety Pack - 3 Flavors'],
                ['name' => 'Size', 'value' => '16 Ounce (Pack of 3)'],
            ],
            'variations_values' => [
                [
                    'variant_name' => 'Flavor Name',
                    'values' => [
                        'Variety Pack - 3 Flavors',
                        'Apple & Yogurt',
                        'Apple & Yogurt (English/French Packaging)',
                        'Bacon, Egg & Cheese',
                        'Banana & Yogurt',
                        'Beef',
                        'Pumpkin & Cinnamon',
                    ],
                ],
                [
                    'variant_name' => 'Size',
                    'values' => [
                        '11 Ounce (Pack of 1)',
                        '12 Ounce (Pack of 1)',
                        '16 Ounce (Pack of 1)',
                        '16 Ounce (Pack of 2)',
                        '16 Ounce (Pack of 3)',
                        '32 Ounce (Pack of 1)',
                        '48 Ounce (Pack of 1)',
                        '56 Ounce (Pack of 1)',
                        '1 Pound (Pack of 1)',
                        '1 Pound (Pack of 2)',
                        '1 Pound (Pack of 4)',
                        '1 Pound (Pack of 18)',
                        '2 Pound (Pack of 3)',
                        '2 Pound (Pack of 4)',
                        '3 Pound (Pack of 1)',
                        '3.5 Pound (Pack of 3)',
                    ],
                ],
            ],
            'variations' => [
                ['asin' => 'B0HDPL2Y61', 'name' => 'Apple & Yogurt 2 Pound (Pack of 4)', 'price' => 34.24, 'color' => null, 'size' => '2 Pound (Pack of 4)'],
                ['asin' => 'B0FBZ6LQKF', 'name' => 'Pumpkin & Cinnamon 1 Pound (Pack of 2)', 'price' => 9.96, 'color' => null, 'size' => '1 Pound (Pack of 2)'],
                ['asin' => 'B0D9ZC64B8', 'name' => 'Apple & Yogurt (English/French Packaging) 1 Pound (Pack of 1)', 'price' => 6.49, 'color' => null, 'size' => '1 Pound (Pack of 1)'],
                ['asin' => 'B07Y1ND3TB', 'name' => 'Variety Pack - 3 Flavors 16 Ounce (Pack of 3)', 'price' => 14.89, 'color' => null, 'size' => '16 Ounce (Pack of 3)'],
                ['asin' => 'B003P9XG22', 'name' => 'Bacon, Egg & Cheese 16 Ounce (Pack of 1)', 'price' => 4.98, 'color' => null, 'size' => '16 Ounce (Pack of 1)'],
                ['asin' => 'B07M5M47FM', 'name' => 'Beef 16 Ounce (Pack of 1)', 'price' => 4.98, 'color' => null, 'size' => '16 Ounce (Pack of 1)'],
            ],
        ];

        $normalized = $this->invokeProtected('normalizeRecord', [$rawRecord, 'B07Y1ND3TB', '11372', 20]);

        $this->assertCount(6, $normalized['variants']);
        $this->assertNotEmpty($normalized['variant_options']);
        $this->assertCount(2, $normalized['variant_options']);
        $this->assertSame('Flavor Name', $normalized['variant_options'][0]['name']);
        $this->assertSame('Size', $normalized['variant_options'][1]['name']);

        $byAsin = [];
        foreach ($normalized['variants'] as $v) {
            $byAsin[$v['asin']] = $v;
        }

        // Overlapping prefix check: "Apple & Yogurt (English/French Packaging)" must not be truncated to "Apple & Yogurt"
        $this->assertSame(
            'Apple & Yogurt (English/French Packaging) / 1 Pound (Pack of 1)',
            $byAsin['B0D9ZC64B8']['title']
        );
        $this->assertSame([
            'Flavor Name' => 'Apple & Yogurt (English/French Packaging)',
            'Size' => '1 Pound (Pack of 1)',
        ], $byAsin['B0D9ZC64B8']['attributes']);

        // Standard 2-dim variant
        $this->assertSame('Apple & Yogurt / 2 Pound (Pack of 4)', $byAsin['B0HDPL2Y61']['title']);
        $this->assertSame([
            'Flavor Name' => 'Apple & Yogurt',
            'Size' => '2 Pound (Pack of 4)',
        ], $byAsin['B0HDPL2Y61']['attributes']);

        // Current ASIN
        $this->assertSame('Variety Pack - 3 Flavors / 16 Ounce (Pack of 3)', $byAsin['B07Y1ND3TB']['title']);
        $this->assertSame([
            'Flavor Name' => 'Variety Pack - 3 Flavors',
            'Size' => '16 Ounce (Pack of 3)',
        ], $byAsin['B07Y1ND3TB']['attributes']);
    }

    public function test_three_dimensional_nested_variants_and_unordered_name_fallback(): void
    {
        $rawRecord = [
            'asin' => 'B000000001',
            'title' => 'Sample Jacket',
            'final_price' => 49.99,
            'is_available' => true,
            'buybox_seller' => 'Amazon.com',
            'variations_values' => [
                ['variant_name' => 'Color', 'values' => ['Black', 'Navy Blue']],
                ['variant_name' => 'Size', 'values' => ['Small', 'Medium', 'Large']],
                ['variant_name' => 'Style', 'values' => ['Regular', 'Slim Fit']],
            ],
            'variations' => [
                ['asin' => 'B000000001', 'name' => 'Navy Blue Medium Slim Fit', 'color' => 'Navy Blue', 'size' => 'Medium'],
                // Unordered name concatenation ("Large Black Regular")
                ['asin' => 'B000000002', 'name' => 'Large Black Regular', 'color' => 'Black', 'size' => 'Large'],
                // Missing value from variations_values resolved via residual fallback ("Tall Fit")
                ['asin' => 'B000000003', 'name' => 'Black Small Tall Fit', 'color' => 'Black', 'size' => 'Small'],
            ],
        ];

        $normalized = $this->invokeProtected('normalizeRecord', [$rawRecord, 'B000000001', '11372', 20]);

        $this->assertSame('Navy Blue / Medium / Slim Fit', $normalized['variants'][0]['title']);
        $this->assertSame(['Color' => 'Navy Blue', 'Size' => 'Medium', 'Style' => 'Slim Fit'], $normalized['variants'][0]['attributes']);

        $this->assertSame('Black / Large / Regular', $normalized['variants'][1]['title']);
        $this->assertSame(['Color' => 'Black', 'Size' => 'Large', 'Style' => 'Regular'], $normalized['variants'][1]['attributes']);

        $this->assertSame('Black / Small / Tall Fit', $normalized['variants'][2]['title']);
        $this->assertSame(['Color' => 'Black', 'Size' => 'Small', 'Style' => 'Tall Fit'], $normalized['variants'][2]['attributes']);
    }

    public function test_build_variant_options_sorts_numbered_sizes_and_numeric_counts_naturally(): void
    {
        $item = [
            'variants' => [
                ['attributes' => ['Size' => 'Size 10', 'Count' => '198']],
                ['attributes' => ['Size' => 'Size 2', 'Count' => '32']],
                ['attributes' => ['Size' => 'Size 1', 'Count' => '96']],
            ],
        ];

        $options = $this->invokeProtected('buildVariantOptions', [$item]);

        $this->assertSame(['Size 1', 'Size 2', 'Size 10'], $options[0]['values']);
        $this->assertSame(['32', '96', '198'], $options[1]['values']);
    }

    public function test_ensure_nested_variant_structure_repairs_legacy_prefetched_items(): void
    {
        $legacyPrefetched = [
            'asin' => 'B07Y1ND3TB',
            'title' => 'Blue Buffalo',
            'variants' => [
                [
                    'asin' => 'B0HDPL2Y61',
                    'title' => 'Apple & Yogurt 2 Pound (Pack of 4)',
                    'attributes' => ['Size' => '2 Pound (Pack of 4)'],
                ],
            ],
            'raw_record' => [
                'variations_values' => [
                    ['variant_name' => 'Flavor Name', 'values' => ['Apple & Yogurt']],
                    ['variant_name' => 'Size', 'values' => ['2 Pound (Pack of 4)']],
                ],
                'variations' => [
                    ['asin' => 'B0HDPL2Y61', 'name' => 'Apple & Yogurt 2 Pound (Pack of 4)', 'size' => '2 Pound (Pack of 4)'],
                ],
            ],
        ];

        $repaired = $this->invokeProtected('ensureNestedVariantStructure', [$legacyPrefetched]);

        $this->assertSame('Apple & Yogurt / 2 Pound (Pack of 4)', $repaired['variants'][0]['title']);
        $this->assertSame([
            'Flavor Name' => 'Apple & Yogurt',
            'Size' => '2 Pound (Pack of 4)',
        ], $repaired['variants'][0]['attributes']);
    }
}
