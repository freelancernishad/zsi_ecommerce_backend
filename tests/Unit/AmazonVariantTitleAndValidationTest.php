<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\AmazonCatalogAuditService;
use App\Services\AmazonContentSanitizer;
use App\Services\AmazonVariantTitleResolver;
use Illuminate\Support\Collection;
use Tests\TestCase;

class AmazonVariantTitleAndValidationTest extends TestCase
{
    private AmazonVariantTitleResolver $resolver;
    private AmazonContentSanitizer $sanitizer;
    private AmazonCatalogAuditService $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new AmazonVariantTitleResolver();
        $this->sanitizer = new AmazonContentSanitizer();
        $this->audit = new AmazonCatalogAuditService($this->resolver, $this->sanitizer);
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
        $this->assertTrue($this->resolver->validateVariantTitle($res['title'], ['Yellow'], [['Black', 'White', 'Yellow']])['valid']);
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

    public function test_boean_pink_title_contains_pink(): void
    {
        $res = $this->resolver->resolve(
            null,
            'Boean Bluetooth Headphones, Wireless Headphones with AI Music Generation',
            ['Pink'],
            [['Black', 'Blue', 'Pink', 'Red', 'Green']]
        );

        $this->assertStringContainsString('Pink', $res['title']);
        $this->assertTrue($this->resolver->validateVariantTitle($res['title'], ['Pink'], [['Black', 'Blue', 'Pink', 'Red', 'Green']])['valid']);
    }

    public function test_amazon_basics_usb_c_replaces_35mm_jack_without_duplicating_black(): void
    {
        $res = $this->resolver->resolve(
            null,
            'Amazon Basics Wired Earbuds with Microphone, In-Ear Headphones, 3.5mm Jack, High Definition Sound, Black',
            ['1 Pack', 'USB-C'],
            [['2 Pack', '1 Pack'], ['3.5mm Aux', 'USB-C']]
        );

        $this->assertStringContainsString('USB-C', $res['title']);
        $this->assertStringNotContainsString('3.5mm Jack', $res['title']);
        $this->assertSame(1, substr_count(strtolower($res['title']), 'black'));
        $this->assertFalse($this->sanitizer->isGenuineColorValue('1 Pack'));
        $this->assertFalse($this->sanitizer->isGenuineColorValue('2 Pack / 3.5mm Aux'));
    }

    public function test_earpods_usb_c_never_garbles_one_size_connector(): void
    {
        $res = $this->resolver->resolve(
            null,
            'Apple EarPods Headphones with Lightning Connector',
            ['One Size', 'USB-C'],
            [['One Size'], ['3.5mm Aux', 'Lightning', 'USB-C']]
        );

        $this->assertStringContainsString('USB-C', $res['title']);
        $this->assertStringNotContainsString('Lightning', $res['title']);
        $this->assertStringNotContainsString('One Size', $res['title']);
        $this->assertTrue($this->resolver->validateVariantTitle($res['title'], ['One Size', 'USB-C'], [['One Size'], ['3.5mm Aux', 'Lightning', 'USB-C']])['valid']);
    }

    public function test_diaper_size_and_count_change_strips_old_weight_range_and_count(): void
    {
        $parentTitle = 'Pampers Swaddlers Diapers, Size 1 (8-14 lbs), 198 Count, Fragrance Free';
        $dims = [['Newborn', 'Preemie', 'Size 1', 'Size 2', 'Size 3', 'Size 4', 'Size 5'], ['58', '84', '120', '198']];
        $res = $this->resolver->resolve(null, $parentTitle, ['Size 4', '120'], $dims);

        $this->assertStringContainsString('Size 4', $res['title']);
        $this->assertStringContainsString('120 Count', $res['title']);
        $this->assertStringNotContainsString('Size 1', $res['title']);
        $this->assertStringNotContainsString('8-14 lbs', $res['title']);
        $this->assertStringNotContainsString('198', $res['title']);
        $this->assertTrue($this->resolver->validateVariantTitle($res['title'], ['Size 4', '120'], $dims, $parentTitle)['valid']);
    }

    public function test_plates_power_strip_tumbler_organizer_and_woody_remove_conflicting_base_tokens(): void
    {
        // 300 Count plates should not retain "100 Count"
        $plates = $this->resolver->resolve(
            null,
            'Amazon Basics Everyday Disposable Paper Plates, 8.62 Inch, 100 Count, Packaging May Vary',
            ['300 Count'],
            [['100 Count (Pack of 1)', '200 Count', '300 Count']]
        );
        $this->assertStringContainsString('300 Count', $plates['title']);
        $this->assertStringNotContainsString('100 Count', $plates['title']);

        // 20FT power strip should not retain "6FT"
        $strip = $this->resolver->resolve(
            null,
            '6FT Power Strip Tower Surge Protector, 16 Outlets',
            ['Black', '20FT without wireless charging'],
            [['Black'], ['6FT without wireless charging', '20FT without wireless charging']]
        );
        $this->assertStringStartsWith('20FT Power Strip', $strip['title']);
        $this->assertStringContainsString('without wireless charging', $strip['title']);
        $this->assertStringNotContainsString('6FT', $strip['title']);

        // 32 Ounces tumbler should not retain "40oz"
        $tumbler = $this->resolver->resolve(
            null,
            'HydroJug Traveler 40oz, Insulated Water Bottle with Handle, Berry Pop',
            ['Black', '32 Ounces'],
            [['Berry Pop', 'Black'], ['32 Ounces', '40 Ounces']]
        );
        $this->assertStringContainsString('32 Ounces', $tumbler['title']);
        $this->assertStringNotContainsString('40oz', $tumbler['title']);
        $this->assertStringNotContainsString('Berry Pop', $tumbler['title']);

        // Organizer A-Double Layer Black should not retain "Beige"
        $org = $this->resolver->resolve(
            null,
            'BAGSMART Electronics Organizer Travel Case for Cords Chargers Phones, Beige',
            ['A-Double Layer Black'],
            [['A-Double Layer Beige', 'A-Double Layer Pink', 'A-Double Layer Black']]
        );
        $this->assertStringContainsString('A-Double Layer Black', $org['title']);
        $this->assertStringNotContainsString('Beige', $org['title']);

        // Disney Buzz Lightyear -> Woody should not become "Woody Lightyear"
        $woody = $this->resolver->resolve(
            null,
            'Disney Store Official Buzz Lightyear Interactive Talking Action Figure from Toy Story',
            ['Woody'],
            [['Buzz', 'Woody', 'Bullseye']]
        );
        $this->assertStringContainsString('Woody', $woody['title']);
        $this->assertStringNotContainsString('Lightyear', $woody['title']);
        $this->assertStringNotContainsString('Buzz', $woody['title']);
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

    public function test_sanitizer_strips_script_junk_and_see_more_boilerplate(): void
    {
        $dirty = '<p>Great earbuds.</p><script>alert(1)</script>(function(f){var _np=(window.P._namespace("DetailPage"));})(); P.when("A").execute(function(){}); <p>› See more product details</p>';
        $flags = $this->sanitizer->detectJunk($dirty);
        $this->assertContains('script_or_js_junk', $flags);
        $this->assertContains('see_more_product_details', $flags);

        $clean = $this->sanitizer->sanitizeDescription($dirty);
        $this->assertStringContainsString('Great earbuds.', $clean);
        $this->assertStringNotContainsString('alert(1)', $clean);
        $this->assertStringNotContainsString('window.P', $clean);
        $this->assertStringNotContainsString('See more product details', $clean);
        $this->assertEmpty($this->sanitizer->detectJunk($clean));
    }

    public function test_duplicate_asin_set_detection_clusters_overlapping_products(): void
    {
        $p1 = new Product(['name' => 'soundcore P30i (Old)', 'sku' => 'AMZ-B0CRTR3PMF', 'amazon_asin' => 'B0CRTR3PMF', 'status' => 'published', 'total_sale' => 5]);
        $p1->id = 765;
        $p1->setRelation('variants', new Collection([
            new ProductVariant(['amazon_asin' => 'B0CRTR3PMF']),
            new ProductVariant(['amazon_asin' => 'B0CRTYZG5C']),
        ]));

        $p2 = new Product(['name' => 'soundcore P30i (New)', 'sku' => 'AMZ-B0CRTYZG5C', 'amazon_asin' => 'B0CRTYZG5C', 'status' => 'published', 'total_sale' => 0]);
        $p2->id = 3679;
        $p2->setRelation('variants', new Collection([
            new ProductVariant(['amazon_asin' => 'B0CRTR3PMF']),
            new ProductVariant(['amazon_asin' => 'B0CRTYZG5C']),
        ]));

        $clusters = $this->audit->detectDuplicateAsinSets(new Collection([$p1, $p2]));
        $this->assertCount(1, $clusters);
        $this->assertSame(2, $clusters[0]['shared_asin_count']);
        $this->assertSame(765, $clusters[0]['recommended_keep_product_id']);
        $this->assertSame([3679], $clusters[0]['review_merge_or_archive_ids']);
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

    public function test_post_sync_validation_flags_sony_mdrex15lp_and_wolfbox_mixed_models(): void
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
            'color' => 'Black',
            'image' => 'https://example.com/black.jpg',
            'price' => 8.99,
            'sku' => 'AMZ-B00Q6P4CMA',
            'amazon_asin' => 'B00Q6P4CMA',
        ]);
        $blackAux->id = 1;

        $pinkUsbc = new ProductVariant([
            'combination_label' => 'Pink / USB-C, Mic',
            'title' => 'Sony IER-EX15C USB-C Wired Earbuds, Pink',
            'color' => 'Pink',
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
        $this->assertTrue(
            collect($pinkEntry['issues'])->contains(fn($i) => str_starts_with($i, 'possible_different_model:'))
        );

        // Also verify WOLFBOX MF60 containing Gray-MF70 is flagged
        $wolfbox = new Product([
            'name' => 'WOLFBOX MF60 Compressed Air Duster, 3-Speed Adjustable',
            'sku' => 'AMZ-B0GF74ZGDZ',
            'is_amazon_product' => true,
            'import_source' => 'amazon',
        ]);
        $wolfbox->id = 2244;
        $mf70 = new ProductVariant([
            'combination_label' => 'Gray-MF70',
            'image' => 'https://example.com/mf70.jpg',
            'amazon_asin' => 'B0GH6YBP54',
        ]);
        $mf70->id = 14643;
        $wolfbox->setRelation('variants', new Collection([$mf70]));
        $this->assertNotNull($this->audit->detectMixedModelReason($wolfbox, $mf70));
    }

    public function test_boean_pink_swaddlers_size0_vacuum_5pack_and_garbled_title_regressions(): void
    {
        // Boean Pink: even when ASIN-fetched child title differs from parent but omits "Pink", must include "Pink"
        $boean = $this->resolver->resolve(
            'Boean Bluetooth Headphones, Wireless Headphones with AI Music Generation (2026)',
            'Boean Bluetooth Headphones, Wireless Headphones with AI Music Generation',
            ['Pink'],
            [['Black', 'Blue', 'Pink', 'Red', 'Green']]
        );
        $this->assertStringContainsString('Pink', $boean['title']);

        // #3259 Swaddlers Size 0 (up to 10 lbs) -> Size 4 / 120
        $swaddlers = $this->resolver->resolve(
            null,
            'Pampers Swaddlers Diapers, Size 0 (up to 10 lbs), 84 Count, Fragrance Free',
            ['Size 4', '120'],
            [['Newborn', 'Preemie', 'Size 1', 'Size 2', 'Size 3', 'Size 4'], ['58', '84', '120']]
        );
        $this->assertStringContainsString('Size 4', $swaddlers['title']);
        $this->assertStringNotContainsString('Size 0', $swaddlers['title']);
        $this->assertStringNotContainsString('up to 10 lbs', $swaddlers['title']);

        // #830 Vacuum Bags 5-Pack -> Large (Pack of 10)
        $vac = $this->resolver->resolve(
            null,
            'Amazon Basics Vacuum Storage Bags, 5-Pack, Large',
            ['Large (Pack of 10)'],
            [['Medium', 'Large', 'Large (Pack of 10)']]
        );
        $this->assertStringContainsString('Large (Pack of 10)', $vac['title']);
        $this->assertStringNotContainsString('5-Pack', $vac['title']);

        // #3283 Little Movers: bare number 198 must NEVER corrupt "(8-14 lbs)" into "(8-198 lbs)"
        $movers = $this->resolver->resolve(
            null,
            'Huggies Baby Diapers Size 1 (8-14 lbs), 198ct',
            ['Size 1', '198'],
            [['Size 1', 'Size 5'], ['14', '132', '198']]
        );
        $this->assertStringNotContainsString('8-198 lbs', $movers['title']);

        // #825 Hefty: "Lavender Vanilla" -> "Citrus Twist" (not "Citrus Twist Vanilla")
        $hefty = $this->resolver->resolve(
            null,
            'Hefty Ultra Strong 13 Gal Kitchen Trash Bags, Lavender Vanilla, 110ct',
            ['40 Count (Pack of 1)', 'Citrus Twist'],
            [['110 Count (Pack of 1)', '40 Count (Pack of 1)'], ['Lavender & Sweet Vanilla', 'Citrus Twist']]
        );
        $this->assertStringContainsString('Citrus Twist', $hefty['title']);
        $this->assertStringNotContainsString('Vanilla', $hefty['title']);

        // #2400 Power Strip: "6FT Power Strip..." -> "20FT Power Strip... - without wireless charging"
        $strip = $this->resolver->resolve(
            null,
            '6FT Power Strip Tower Surge Protector, 16 Outlets',
            ['Black', '20FT without wireless charging'],
            [['Black'], ['6FT without wireless charging', '20FT without wireless charging']]
        );
        $this->assertStringStartsWith('20FT Power Strip', $strip['title']);

        // Plain color extraction strips style/code/pack clutter
        $this->assertSame('Black', $this->sanitizer->extractPlainColor('A-Double Layer Black'));
        $this->assertSame('White', $this->sanitizer->extractPlainColor('White 6-Pack'));
        $this->assertSame('Gray', $this->sanitizer->extractPlainColor('Gray-MF70'));
        $this->assertSame('Purple', $this->sanitizer->extractPlainColor('Aa11 Purple'));
        $this->assertSame('Mesa', $this->sanitizer->extractPlainColor('Mesa - 728N'));

        // Orphaned JS tail stripping (#2335)
        $this->assertSame('iPhone 16', $this->sanitizer->sanitizeDescription('}); })); iPhone 16'));

        // Suspicious fallback price detection (#3289 WaterWipes Pack of 1 OOS = $43.97 = Pack of 12)
        $wipes = new Product(['name' => 'WaterWipes', 'price' => 11.87]);
        $wipes->id = 3289;
        $v12 = new ProductVariant(['combination_label' => '60 Count (Pack of 12)', 'price' => 43.97, 'available_quantity' => 20]);
        $v12->id = 1;
        $v1 = new ProductVariant(['combination_label' => '60 Count (Pack of 1)', 'price' => 43.97, 'available_quantity' => 0]);
        $v1->id = 2;
        $wipes->setRelation('variants', new Collection([$v12, $v1]));
        $flagged = $this->audit->detectSuspiciousFallbackPrices($wipes);
        $this->assertCount(1, $flagged);
        $this->assertSame(2, $flagged[0]['variant_id']);
    }

    public function test_iams_strips_amazon_pipe_subtitle_and_does_not_duplicate_equivalent_weight_suffix(): void
    {
        $dims = [
            ['Beef & Rice', 'Chicken'],
            ['5 Pound (Pack of 1)', '7 Pound (Pack of 1)', '15 Pound (Pack of 1)', '30 Pound (Pack of 1)', '38.5 Pound (Pack of 1)'],
        ];

        // 1. Raw Amazon title with pipe marketing subtitle + equivalent "5 lb" vs "5 Pound (Pack of 1)"
        $res5lb = $this->resolver->resolve(
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 5 lb | Real Beef #1 Ingredient, no fillers or Artificial Flavors, glucosamine & chondroitin, Supports Bones, Joints & Muscles',
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 5 lb',
            ['Beef & Rice', '5 Pound (Pack of 1)'],
            $dims
        );
        $this->assertSame(
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 5 lb',
            $res5lb['title']
        );

        // 2. Previously saved dirty title with both pipe subtitle AND redundant trailing " - 30 Pound (Pack of 1)"
        $res30lb = $this->resolver->resolve(
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 30 lb | Real Beef #1 Ingredient, no fillers or Artificial Flavors, glucosamine & chondroitin, Supports Bones, Joints & Muscles - 30 Pound (Pack of 1)',
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 5 lb',
            ['Beef & Rice', '30 Pound (Pack of 1)'],
            $dims
        );
        $this->assertSame(
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 30 lb',
            $res30lb['title']
        );

        // 3. Variant title with "7 lb. Bag" missing flavor "Chicken" keeps Chicken but drops redundant "7 Pound (Pack of 1)"
        $res7lb = $this->resolver->resolve(
            'IAMS Proactive Health Minichunks Premium Dry Dog Food, Adult Dog Food Dry Recipe, 7 lb. Bag - Chicken, 7 Pound (Pack of 1)',
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 5 lb',
            ['Chicken', '7 Pound (Pack of 1)'],
            $dims
        );
        $this->assertSame(
            'IAMS Proactive Health Minichunks Premium Dry Dog Food, Adult Dog Food Dry Recipe, 7 lb. Bag - Chicken',
            $res7lb['title']
        );

        // 4. Short "Brand Model | Product Type" title must NOT be truncated
        $this->assertSame(
            'Sony WH-1000XM5 | Wireless Noise Canceling Headphones',
            $this->resolver->sanitizeAmazonTitle('Sony WH-1000XM5 | Wireless Noise Canceling Headphones')
        );

        // 5. Multi-pack "(Pack of 2)" is NOT considered satisfied by bare "5 lb"
        $resPack2 = $this->resolver->resolve(
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 5 lb',
            'IAMS Proactive Health Adult Minichunks Dry Dog Food, Beef & Rice, 5 lb',
            ['Beef & Rice', '5 Pound (Pack of 2)'],
            [['Beef & Rice'], ['5 Pound (Pack of 1)', '5 Pound (Pack of 2)']]
        );
        $this->assertStringContainsString('Pack of 2', $resPack2['title']);
    }

    public function test_fixes_everything_pet_title_corruption_oz_lb_equivalence_and_spec_sanitization(): void
    {
        // #317: Must NOT corrupt "(4 Packs of 12)" into "(3 Ounce (Pack of 48) of 12)"
        $res317 = $this->resolver->resolve(
            'Fancy Feast Medleys Florentine Wet Cat Food Variety Pack - (4 Packs of 12) 3 oz. Cans',
            'Purina Fancy Feast Medleys Florentine Wet Cat Food, 3 oz. Cans, 2x12 Pack',
            ['3 Ounce (Pack of 48)'],
            [['3 Ounce (Pack of 24)', '3 Ounce (Pack of 48)']]
        );
        $this->assertStringNotContainsString('of 12)', $res317['title']);

        // #427: Must NOT corrupt "(18 Rolls of 15)" into "1 Count (Pack of 270) of 15)"
        $res427 = $this->resolver->resolve(
            'Amazon Basics Dog Poop Bags, Lavender Scented, 13" x 9", 270 Count (18 Rolls of 15)',
            'Amazon Basics Dog Poop Bags, Lavender Scented, 13" x 9", 270 Count (18 Rolls of 15)',
            ['Lavender', '1 Count (Pack of 270)'],
            [['Lavender', 'Unscented'], ['1 Count (Pack of 270)', '1 Count (Pack of 810)']]
        );
        $this->assertStringNotContainsString('of 15)', $res427['title']);

        // #388: "90 Ct" satisfies "90 Count (Pack of 1) - Standard" without duplicating "- 90 Count - Standard"
        $res388 = $this->resolver->resolve(
            'Zesty Paws Dog Allergy Chews, Dog Itching Skin Relief, Salmon, 90 Ct',
            'Zesty Paws Dog Allergy Chews, Dog Itching Skin Relief, Lamb, 90 Ct',
            ['Salmon', '90 Count (Pack of 1) - Standard'],
            [['Salmon', 'Lamb'], ['90 Count (Pack of 1) - Standard', '250 Count (Pack of 1) - Standard']]
        );
        $this->assertSame('Zesty Paws Dog Allergy Chews, Dog Itching Skin Relief, Salmon, 90 Ct', $res388['title']);

        // #1658: "25 oz" satisfies "1.56 Pound (Pack of 1)" without appending "- 1.56 Pound"
        $res1658 = $this->resolver->resolve(
            "Stella & Chewy's Freeze-Dried Raw Dinner Patties - Absolutely Rabbit Recipe - 25 oz",
            "Stella & Chewy's Freeze-Dried Raw Dinner Patties - Beef Recipe - 25 oz",
            ['Rabbit', '1.56 Pound (Pack of 1)'],
            [['Beef', 'Rabbit'], ['1.56 Pound (Pack of 1)', '14 Ounce (Pack of 1)']]
        );
        $this->assertSame("Stella & Chewy's Freeze-Dried Raw Dinner Patties - Absolutely Rabbit Recipe - 25 oz", $res1658['title']);

        // #1664: Does not repeat "Standard" when appending dimensions from "Standard (53\" x 56\")"
        $res1664 = $this->resolver->resolve(
            'Blue Standard Dog Car Hammock Back Seat Cover, Machine Washable',
            'Blue Standard Dog Car Hammock Back Seat Cover, Machine Washable',
            ['Blue', 'Standard (53" x 56")'],
            [['Blue', 'Black'], ['Standard (53" x 56")', 'X-Large (59" x 63")']]
        );
        $this->assertSame('Blue Standard Dog Car Hammock Back Seat Cover, Machine Washable - (53" x 56")', $res1664['title']);

        // #1625: Strips contradictory "(Pack of 1)" when "4pk" is present
        $res1625 = $this->resolver->resolve(
            'Greenies Teenie Original Natural Dental Dog Treats, Chicken, 260 Count (Pack of 1), 4pk',
            'Greenies Teenie Original Natural Dental Dog Treats, Chicken, 43 Count',
            ['Original', '260 Count (Pack of 1)'],
            [['Original'], ['43 Count (Pack of 1)', '260 Count (Pack of 1)']]
        );
        $this->assertStringNotContainsString('(Pack of 1)', $res1625['title']);

        // Sanitizer: pack weight math, bogus weight, placeholder dims, and marketplace junk
        $sanitizer = new \App\Services\AmazonContentSanitizer();
        $this->assertSame('5.63 pounds', $sanitizer->sanitizeVariantWeight('3 ounces', '3 Ounce (Pack of 30)'));
        $this->assertSame('5 pounds', $sanitizer->sanitizeVariantWeight('1.12 ounces', '5 Pound (Pack of 1)'));
        $this->assertSame('35 pounds', $sanitizer->sanitizeVariantWeight('18.5 pounds', '35 Pound (Pack of 1)'));
        $this->assertSame('15.8 ounces', $sanitizer->sanitizeVariantWeight('7.9 ounces', '60 Count (Pack of 1)', 'Greenies Pill Pockets Large 15.8 oz'));

        // #431: Strips redundant "(120 Count (Pack of 1))" after "120 Plant Based Bags"
        $res431 = $this->resolver->resolve(
            'Certified Home Compostable Dog Poop Bags, 120 Plant Based Bags (120 Count (Pack of 1)) - Maize Yellow',
            'Certified Home Compostable Dog Poop Bags, 270 Plant Based Bags (18 Rolls)',
            ['Maize Yellow', '120 Count (Pack of 1)'],
            [['Maize Yellow', 'Forest Green'], ['120 Count (Pack of 1)', '270 Count (Pack of 1)']]
        );
        $this->assertStringNotContainsString('(120 Count', $res431['title']);
        $this->assertNull($sanitizer->sanitizeVariantWeight('0.01 ounces', 'Small', 'gonicc Dog Nail Clippers'));
        $this->assertNull($sanitizer->sanitizeVariantWeight('2.08 ounces', '60 Count', 'Amazon Basics Pee Pads 60-Pack'));
        $this->assertNull($sanitizer->sanitizeVariantDimensions('1 x 1 x 1 inches; 4.5 pounds', '4.5 pounds', 'Fancy Feast'));
        $this->assertNull($sanitizer->sanitizeVariantDimensions('3 x 3 x 3 inches', '5 pounds', 'Fromm Dog Food'));
        $this->assertSame('10 x 6 x 4 inches', $sanitizer->sanitizeVariantDimensions('10 x 6 x 4 inches; 1.12 ounces', '5 pounds', 'Blue Buffalo'));

        $dirtyDesc = '<ul><li>Great food made with 60 0D oxford.</li><li>Earn points in the myPurina app!</li><li>An Amazon Brand.</li><li>From the Manufacturer</li></ul>';
        $cleanDesc = $sanitizer->sanitizeDescription($dirtyDesc);
        $this->assertStringContainsString('600D oxford', $cleanDesc);
        $this->assertStringNotContainsString('myPurina', $cleanDesc);
        $this->assertStringNotContainsString('An Amazon Brand', $cleanDesc);
        $this->assertStringNotContainsString('From the Manufacturer', $cleanDesc);

        // Multi-pack single-unit bullet alignment (#1662, #1660, #1659, #1657)
        $packAligned = $sanitizer->alignPackCountInDescription(
            '<li>Contains One (1) 36-oz bag of Steak dog treats</li>',
            'Blue Buffalo Nudges Grillers Steak, 36 Ounce (Pack of 3)'
        );
        $this->assertStringContainsString('Contains 3 36-oz bags', $packAligned);
        $this->assertStringContainsString(
            'Contains: 5 16-oz bags',
            $sanitizer->alignPackCountInDescription('<li>Contains: One (1) 16-oz bag of Steak</li>', 'Steak / 16 Ounce (Pack of 5)')
        );
        $this->assertStringContainsString(
            'CONTAINS 2 (8-oz.) bags',
            $sanitizer->alignPackCountInDescription('<li>CONTAINS 1 (8-oz.) bag of Milk-Bone</li>', '8 Ounce (Pack of 2)')
        );
    }

    public function test_goldenmark_tight_pipe_and_brand_extraction(): void
    {
        // #4263: Tight "|" in "Xbox X|S" must NOT truncate title or split variant option values
        $g920Title = 'Logitech G920 Racing Wheel and Pedals for Xbox X|S, Xbox One, PC/Mac';
        $this->assertSame($g920Title, $this->resolver->sanitizeAmazonTitle($g920Title));

        // Spaced " | " marketing tail is still stripped
        $this->assertSame(
            'IAMS Proactive Health Adult Dry Dog Food, 5 lb',
            $this->resolver->sanitizeAmazonTitle('IAMS Proactive Health Adult Dry Dog Food, 5 lb | Real Beef #1 Ingredient, No Fillers')
        );

        $xboxVariant = new ProductVariant([
            'combination_label' => 'Xbox X|S, Xbox One, PC/Mac / Wheel + Pedal',
        ]);
        $extracted = $this->resolver->extractVariantOptionValues($xboxVariant);
        $this->assertSame(['Xbox X|S, Xbox One, PC/Mac', 'Wheel + Pedal'], $extracted);

        // Brand extraction fallbacks & storefront wrapper cleanup
        $this->assertSame('Sol de Janeiro', \Amazon\Services\AmazonCustomScraperService::extractBrandName(['brand' => 'Visit the Sol de Janeiro Store']));
        $this->assertSame('La Roche-Posay', \Amazon\Services\AmazonCustomScraperService::extractBrandName(['brand' => '', 'details' => ['brand' => 'Brand: La Roche-Posay']]));
        $this->assertSame('Neutrogena', \Amazon\Services\AmazonCustomScraperService::extractBrandName(['brand' => null, 'specifications' => [['name' => 'Brand', 'value' => 'Neutrogena']]]));
        $this->assertSame('Melissa & Doug', \Amazon\Services\AmazonCustomScraperService::extractBrandName(['brand' => 'Generic', 'byline' => 'Visit the Melissa & Doug Store']));
        $this->assertSame('Kitsch', \Amazon\Services\AmazonCustomScraperService::extractBrandName(['details' => ['manufacturer' => 'Kitsch']]));
        $this->assertSame('', \Amazon\Services\AmazonCustomScraperService::extractBrandName(['details' => ['manufacturer' => 'Johnson & Johnson']], false));
        $this->assertSame('Johnson & Johnson', \Amazon\Services\AmazonCustomScraperService::extractManufacturerName(['details' => ['manufacturer' => 'Johnson & Johnson']]));
        $this->assertSame('', \Amazon\Services\AmazonCustomScraperService::extractBrandName(['brand' => 'Generic']));

        // Parent weight sanitization with empty/null label must never throw TypeError
        $this->assertNull($this->sanitizer->sanitizeVariantWeight('0.01 oz', null, 'Neutrogena Makeup Remover Towelettes, 20 Ct'));
        $this->assertSame('5.6 oz', $this->sanitizer->sanitizeVariantWeight('5.6 oz', '', 'Neutrogena Makeup Remover Towelettes, 20 Ct'));
    }
}
