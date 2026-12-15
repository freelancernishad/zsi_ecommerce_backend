<?php

namespace Tests\Unit;

use Amazon\Services\AmazonCustomScraperService;
use Amazon\Services\AmazonImportService;
use Tests\TestCase;

class AmazonSyncFixesTest extends TestCase
{
    public function test_delayed_shipping_availability_detection(): void
    {
        $service = new AmazonCustomScraperService($this->createMock(AmazonImportService::class));

        // Must flag delayed / backorder / out-of-stock texts as unavailable
        $this->assertTrue($service->isDelayedOrUnavailableAvailability('Usually ships within 1 to 2 months'));
        $this->assertTrue($service->isDelayedOrUnavailableAvailability('Usually ships within 2 to 4 weeks.'));
        $this->assertTrue($service->isDelayedOrUnavailableAvailability('Available to ship in 1-2 weeks'));
        $this->assertTrue($service->isDelayedOrUnavailableAvailability('Temporarily out of stock.'));
        $this->assertTrue($service->isDelayedOrUnavailableAvailability('Currently unavailable.'));
        $this->assertTrue($service->isDelayedOrUnavailableAvailability('In stock soon.'));
        $this->assertTrue($service->isDelayedOrUnavailableAvailability('Pre-order now'));

        // Must NOT flag genuine in-stock texts
        $this->assertFalse($service->isDelayedOrUnavailableAvailability('In Stock'));
        $this->assertFalse($service->isDelayedOrUnavailableAvailability('In Stock.'));
        $this->assertFalse($service->isDelayedOrUnavailableAvailability('Only 3 left in stock - order soon.'));
        $this->assertFalse($service->isDelayedOrUnavailableAvailability('Only 1 left in stock (more on the way).'));
        $this->assertFalse($service->isDelayedOrUnavailableAvailability(''));
        $this->assertFalse($service->isDelayedOrUnavailableAvailability(null));
    }

    public function test_normalize_full_product_marks_delayed_variant_unavailable_and_extracts_dimensions_and_barcode(): void
    {
        $service = new AmazonCustomScraperService($this->createMock(AmazonImportService::class));

        $raw = [
            'asin' => 'B000XZA09I',
            'title' => 'Blue Buffalo Life Protection Formula Fish Adult Dry Dog Food, 15 lb',
            'brand' => 'Blue Buffalo',
            'price' => ['amount' => 43.98, 'currency' => 'USD'],
            'availability' => [
                'text' => 'Usually ships within 1 to 2 months',
                'is_in_stock' => true,
                'quantity_left' => null,
            ],
            'details' => [
                'item_weight' => '15 Pounds',
                'product_dimensions' => '20 x 14 x 5 inches',
            ],
            'identifiers' => [
                'upc' => '840243100123',
            ],
            'variations' => [
                'dimensions' => [
                    ['key' => 'flavor_name', 'name' => 'Flavor Name'],
                    ['key' => 'size_name', 'name' => 'Size'],
                ],
                'products' => [
                    [
                        'asin' => 'B000XZA09I',
                        'is_current' => true,
                        'attributes' => ['Flavor Name' => 'Fish & Brown Rice', 'Size' => '15 Pound (Pack of 1)'],
                        'price' => 43.98,
                        'availability' => ['text' => 'Usually ships within 1 to 2 months', 'is_in_stock' => true],
                    ],
                    [
                        'asin' => 'B0GQW5RRXY',
                        'is_current' => false,
                        'attributes' => ['Flavor Name' => 'Lamb', 'Size' => '40 Pound (Pack of 1)'],
                        'price' => 59.54,
                        'availability' => ['text' => 'In Stock', 'is_in_stock' => true],
                    ],
                ],
            ],
        ];

        $norm = $service->normalizeFullProduct($raw, 20);

        $this->assertFalse($norm['available']);
        $this->assertSame(0, $norm['stock']);
        $this->assertSame(15.0, $norm['weight']);
        $this->assertSame('lb', $norm['weight_unit']);
        $this->assertSame(14.0, $norm['width']);
        $this->assertSame(5.0, $norm['height']);
        $this->assertSame('840243100123', $norm['barcode']);

        $fish15 = collect($norm['variants'])->firstWhere('asin', 'B000XZA09I');
        $lamb40 = collect($norm['variants'])->firstWhere('asin', 'B0GQW5RRXY');

        $this->assertFalse($fish15['available']);
        $this->assertSame(0, $fish15['stock']);
        $this->assertTrue($lamb40['available']);
        $this->assertSame(20, $lamb40['stock']);
        $this->assertSame('Lamb / 40 Pound (Pack of 1)', $lamb40['title']);
    }

    public function test_variant_title_resolver_deduplicates_box_and_pack_counts(): void
    {
        $resolver = new \App\Services\AmazonVariantTitleResolver();

        $puppy = $resolver->resolve(
            'Milk-Bone Original Biscuits Dog Treats for Puppies, 6 Boxes',
            'Milk-Bone Original Biscuits Large Dog Treats, 10 Lb.',
            ['Puppy', '16 Ounce (Pack of 6)'],
            [['Large', 'Medium', 'Small', 'Mini', 'Puppy'], ['10 Pound (Pack of 1)', '16 Ounce (Pack of 6)']]
        );
        $this->assertSame('Milk-Bone Original Biscuits Dog Treats for Puppies, 6 Boxes - 16 Ounce', $puppy['title']);

        $mini = $resolver->resolve(
            'Milk-Bone Mini’s Original Biscuits, Mini Dog Treats, 6 Boxes',
            'Milk-Bone Original Biscuits Large Dog Treats, 10 Lb.',
            ['Mini', '15 Ounce (Pack of 6)'],
            [['Large', 'Medium', 'Small', 'Mini', 'Puppy'], ['10 Pound (Pack of 1)', '15 Ounce (Pack of 6)']]
        );
        $this->assertSame('Milk-Bone Mini’s Original Biscuits, Mini Dog Treats, 6 Boxes - 15 Ounce', $mini['title']);

        $large2x4 = $resolver->resolve(
            'Milk-Bone Original Biscuits Large Dog Treats, 2 (4 Lb.) Boxes',
            'Milk-Bone Original Biscuits Large Dog Treats, 10 Lb.',
            ['Large', '4 Pound (Pack of 2)'],
            [['Large', 'Medium', 'Small', 'Mini', 'Puppy'], ['10 Pound (Pack of 1)', '4 Pound (Pack of 2)']]
        );
        $this->assertSame('Milk-Bone Original Biscuits Large Dog Treats, 2 (4 Lb.) Boxes', $large2x4['title']);

        // Comma spacing and bundle flavor preservation
        $bundle = $resolver->resolve(
            'Milk-Bone Variety Dog Treats,Chicken and Beef Bundle, 24 Oz.',
            'Milk-Bone Original Dog Treats, Chicken, 24 Oz.',
            ['Variety: Chicken and Beef', '24 Ounce (Pack of 1)'],
            [['Chicken', 'Beef', 'Variety: Chicken and Beef'], ['24 Ounce (Pack of 1)']]
        );
        $this->assertStringContainsString('Chicken and Beef', $bundle['title']);
        $this->assertStringContainsString(', Chicken', $bundle['title']);

        // #1626 Food,15 comma-digit spacing + 15 lb Bag container equivalence (no triple duplication)
        $salmon15 = $resolver->resolve(
            'Purina Pro Plan Complete Essentials Shredded Blend Dry Dog Food,15 lb. Bag',
            'Purina Pro Plan Complete Essentials Shredded Blend Dry Dog Food, 35 lb. Bag',
            ['Salmon & Rice', '15 lb Bag (Pack of 1)'],
            [['Salmon & Rice', 'Chicken & Rice'], ['15 lb Bag (Pack of 1)', '35 Pound (Pack of 1)']]
        );
        $this->assertSame('Purina Pro Plan Complete Essentials Shredded Blend Dry Dog Food, 15 lb. Bag - Salmon & Rice', $salmon15['title']);

        // #403 XL / X-Large equivalence & trailing comma / Small, Small dedup
        $woofXl = $resolver->resolve(
            'WOOF Pupsicle Peanut Butter & Beef Refill Pops Dog Treats, XL, 5 Count',
            'WOOF Pupsicle Peanut Butter & Beef Refill Pops Dog Treats, Large, 7 Count',
            ['Beef', 'X-Large 5 Count'],
            [['Chicken', 'Beef', 'Birthday'], ['X-Large 5 Count', 'Large 7 Count']]
        );
        $this->assertSame('WOOF Pupsicle Peanut Butter & Beef Refill Pops Dog Treats, XL, 5 Count', $woofXl['title']);

        $woofSmall = $resolver->resolve(
            'WOOF Pupsicle Chicken Refill Pops Dog Treats, Small, Small 20 Count,',
            'WOOF Pupsicle Peanut Butter & Beef Refill Pops Dog Treats, Large, 7 Count',
            ['Chicken', 'Small 20 Count'],
            [['Chicken', 'Beef'], ['Small 20 Count', 'Large 7 Count']]
        );
        $this->assertSame('WOOF Pupsicle Chicken Refill Pops Dog Treats, Small 20 Count', $woofSmall['title']);

        // #1625 Variety Pack unordered multi-flavor dedup
        $greeniesVar = $resolver->resolve(
            'Greenies Teenie Dental Dog Treats, Mint, Original, & Blueberry, 130 Count',
            'Greenies Teenie Original Natural Dental Dog Treats, Chicken, 43 Count',
            ['Original, Blueberry, & Mint Variety Pack', '130 Count (Pack of 1)'],
            [['Original', 'Mint', 'Blueberry', 'Original, Blueberry, & Mint Variety Pack'], ['43 Count (Pack of 1)', '130 Count (Pack of 1)']]
        );
        $this->assertSame('Greenies Teenie Dental Dog Treats, Mint, Original, & Blueberry, 130 Count', $greeniesVar['title']);

        // #1629 Lamb & Oat Meal vs "Lamb and Oat Meal" (& vs and equivalence)
        $purinaLamb = $resolver->resolve(
            'Purina Pro Plan Sensitive Skin and Sensitive Stomach Dog Food Lamb and Oat Meal Formula - 16 lb. Bag',
            'Purina Pro Plan Sensitive Skin & Stomach Dry Dog Food, Salmon, 30 lb Bag',
            ['Lamb & Oat Meal', '16 Pound (Pack of 1)'],
            [['Salmon & Rice', 'Lamb & Oat Meal'], ['16 Pound (Pack of 1)', '30 Pound (Pack of 1)']]
        );
        $this->assertSame('Purina Pro Plan Sensitive Skin and Sensitive Stomach Dog Food Lamb and Oat Meal Formula - 16 lb. Bag', $purinaLamb['title']);

        // #339 Multi-bag weight equivalence: "(4) 4 lb. Bags" = 16 lb (must NOT become "(4) 16 Pound Bags" or append "- 4 Pound (Pack of 4)")
        $purinaChicken16 = $resolver->resolve(
            'Purina ONE Chicken and Rice Formula Dry Dog Food - (4) 4 lb. Bags',
            'Purina ONE Lamb and Rice Formula Dry Dog Food for Digestive Support',
            ['Chicken', '16 Pound (Pack of 1)'],
            [['Chicken', 'Lamb'], ['16 Pound (Pack of 1)', '31.1 Pound (Pack of 1)']]
        );
        $this->assertSame('Purina ONE Chicken and Rice Formula Dry Dog Food - (4) 4 lb. Bags', $purinaChicken16['title']);

        $purinaLamb4x4 = $resolver->resolve(
            'Purina ONE Lamb and Rice Dry Dog Food, (4) 4 lb Bags',
            'Purina ONE Lamb and Rice Formula Dry Dog Food for Digestive Support',
            ['Lamb', '4 Pound (Pack of 4)'],
            [['Chicken', 'Lamb'], ['4 Pound (Pack of 4)', '8 Pound (Pack of 1)']]
        );
        $this->assertSame('Purina ONE Lamb and Rice Dry Dog Food, (4) 4 lb Bags', $purinaLamb4x4['title']);
    }

    public function test_normalize_full_product_handles_asin_mismatch_rating_scope_and_separate_aplus(): void
    {
        $service = new \Amazon\Services\AmazonCustomScraperService(
            $this->createMock(\Amazon\Services\AmazonImportService::class)
        );

        $raw = [
            'asin' => 'B0018CLXTG',
            'title' => 'Milk-Bone Original Biscuits Large Dog Treats, 10 Lb.',
            'price' => ['amount' => 19.99, 'currency' => 'USD'],
            'stock_summary' => ['is_in_stock' => true, 'status_text' => 'In Stock'],
            'bullets' => ['Parent bullet'],
            'aplus_description' => 'From the brand Visit the Store',
            'details' => [
                'package_weight' => '10.4 Pounds',
                'item_weight' => '1.21 ounces',
            ],
            'variations' => [
                'dimensions' => ['Style', 'Size'],
                'products' => [
                    [
                        'asin' => 'B01N6WKDYF',
                        'title' => 'Milk-Bone Puppy Biscuits, 6 Boxes',
                        'attributes' => ['Style' => 'Puppy', 'Size' => '16 Ounce (Pack of 6)'],
                        'price' => ['amount' => 28.18, 'currency' => 'USD'],
                        'bullets' => ['MADE WITH DHA: Brain development'],
                        'aplus_description' => 'Brand story content',
                        'rating' => 4.9,
                        'review_count' => 722,
                        'rating_scope' => 'variant',
                        'weight' => '6.2 Pounds',
                        'availability' => ['text' => 'In Stock', 'is_in_stock' => true],
                    ],
                    [
                        'asin' => 'B0HDPQHX63',
                        'asin_mismatch' => true,
                        'title' => 'Wrong Redirected Parent Title',
                        'attributes' => ['Style' => 'Large', 'Size' => '24 Ounce (Pack of 12)'],
                        'price' => ['amount' => 19.99, 'currency' => 'USD'],
                        'bullets' => ['Should never be copied'],
                        'images' => ['https://example.com/wrong.jpg'],
                        'available' => false,
                        'is_in_stock' => false,
                        'availability' => ['text' => 'Currently unavailable.', 'is_in_stock' => false],
                    ],
                ],
            ],
        ];

        $norm = $service->normalizeFullProduct($raw, 20);

        $this->assertSame(10.4, $norm['weight']);
        $this->assertSame('lb', $norm['weight_unit']);
        $this->assertStringNotContainsString('Visit the Store', (string) $norm['description']);

        $puppy = collect($norm['variants'])->firstWhere('asin', 'B01N6WKDYF');
        $mismatched = collect($norm['variants'])->firstWhere('asin', 'B0HDPQHX63');

        $this->assertSame('variant', $puppy['rating_scope']);
        $this->assertSame(722, $puppy['review_count']);
        $this->assertSame('6.2 Pounds', $puppy['weight']);
        $this->assertSame('Brand story content', $puppy['aplus_description']);
        $this->assertStringNotContainsString('Brand story content', (string) $puppy['description']);

        $this->assertTrue($mismatched['asin_mismatch']);
        $this->assertNull($mismatched['description']);
        $this->assertNull($mismatched['images']);
        $this->assertFalse($mismatched['available']);
        $this->assertSame(0, $mismatched['stock']);
        $this->assertSame(0.0, $mismatched['price']);
    }
}

