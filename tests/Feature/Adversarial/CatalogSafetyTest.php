<?php

namespace Tests\Feature\Adversarial;

use Amazon\Services\AmazonMarketplace;
use Amazon\Services\AmazonScraperService;
use App\Services\AmazonContentSanitizer;
use App\Services\HtmlSanitizer;
use App\Services\ProductDescriptionFallback;
use App\Services\ProductImageSearchService;
use App\Services\SupplierPriceCompareService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Audit 25 Dec 2026: outside pictures, HTML cleaning and server-side requests (issues 103, 123, 157, 158). */
class CatalogSafetyTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    /** A PNG header that claims this size; there is no picture data behind it. */
    private function pngHeader(int $width, int $height): string
    {
        $ihdr = 'IHDR' . pack('NN', $width, $height) . "\x08\x02\x00\x00\x00";

        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr)) . str_repeat("\0", 200);
    }

    private function realPng(int $shade): string
    {
        $img = imagecreatetruecolor(64, 64);
        imagefill($img, 0, 0, imagecolorallocate($img, $shade, 20, 200));
        imagefilledellipse($img, 32, 32, 30, 30, imagecolorallocate($img, 250, $shade, 10));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    public function test_158_huge_picture_is_refused_before_it_is_opened(): void
    {
        $huge = $this->pngHeader(20000, 20000);
        $this->assertNull((new ProductImageSearchService())->extractImageSignature($huge));

        $this->post('/api/ecommerce/products/image-search',
            ['image' => UploadedFile::fake()->createWithContent('a.png', $huge)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'This picture is too large. Please use a picture with less than 25 megapixels.']);
    }

    public function test_158_ai_budget_stops_the_ai_but_not_the_search(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.image_search.ai_daily_limit' => 1]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [
            ['text' => '{"label":"blue lamp","keywords":["lamp"]}'],
        ]]]]])]);

        foreach ([10, 90, 170] as $shade) {
            $this->post('/api/ecommerce/products/image-search',
                ['image' => UploadedFile::fake()->createWithContent('a.png', $this->realPng($shade))], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('success', true);
        }
        Http::assertSentCount(1);
    }

    public static function dirtyHtml(): array
    {
        return array_map(fn ($h) => [$h], [
            '<img/src=x/onerror=alert(1)>', "<img src=x\nonerror=alert(1)>", '<img src="x"onerror="alert(1)">', '<IMG SRC=x ONERROR=alert(1)>',
            '<a/href="java&#10;script:alert(1)">x</a>', '<a href="&#106;avascript:alert(1)">x</a>', "<a href='\x01javascript:alert(1)'>x</a>",
            '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>', '<a href="vbscript:msgbox(1)">x</a>', '<svg/onload=alert(1)>',
            '<svg><script>alert(1)</script></svg>', '<p/style="background:url(javascript:alert(1))">x</p>', '<body onload=alert(1)>',
            '<iframe srcdoc="<script>alert(1)</script>"></iframe>', '<scr<script>ipt>alert(1)</scr</script>ipt>',
            '<math><mtext></p><style><img title="</style><img src=x onerror=alert(1)>">', '<object data="javascript:alert(1)"></object>',
            '<form action="javascript:alert(1)"><input type=submit></form>', '<img src="x` `<script>alert(1)</script>"` `>',
            '<div onmouseover/=/alert(1)>x</div>', '<a href="https://ok.example" onclick="alert(1)" formaction="javascript:alert(1)">x</a>',
        ]);
    }

    #[DataProvider('dirtyHtml')]
    public function test_157_no_active_code_is_left(string $dirty): void
    {
        foreach ([HtmlSanitizer::clean($dirty), app(AmazonContentSanitizer::class)->sanitizeDescriptionForProduct("<p>Nice lamp</p>{$dirty}", 'Lamp'),
            \Walmart\Helpers\WalmartHelper::sanitizeHtml($dirty)] as $clean) {
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="UTF-8"><body>' . $clean . '</body>');
            foreach ($dom->getElementsByTagName('*') as $el) {
                $this->assertNotContains(strtolower($el->nodeName), ['script', 'style', 'svg', 'math', 'iframe', 'object', 'form', 'input'], $clean);
                foreach ($el->attributes as $attr) {
                    $this->assertDoesNotMatchRegularExpression('/^(on|style|formaction|srcdoc)/i', $attr->nodeName, $clean);
                    $this->assertDoesNotMatchRegularExpression('/^[\x00-\x20]*(javascript|data|vbscript)\s*:/i', $attr->nodeValue, $clean);
                }
            }
        }
    }

    public function test_157_normal_product_texts_stay_as_they_are(): void
    {
        foreach (['Salt & Pepper, 5 > 3', '<p>Hi <strong>there</strong></p>',
            '<table class="t"><tbody><tr><th colspan="2" colwidth="100">A</th><td>B</td></tr></tbody></table>',
            '<p><a class="c" href="https://a.example/x?b=1&amp;c=2" target="_blank" rel="noopener noreferrer">x</a></p>',
            '<ul><li><img src="https://a.example/p.jpg" class="my-4" loading="lazy" alt="Lamp"></li></ul>'] as $html) {
            $this->assertEquals($this->attributesSorted($html), $this->attributesSorted(HtmlSanitizer::clean($html)));
        }
    }

    private function attributesSorted(string $html): string
    {
        return preg_replace_callback('/<(\w+)((?:\s[\w-]+="[^"]*")+)>/', function ($m) {
            preg_match_all('/\s[\w-]+="[^"]*"/', $m[2], $a);
            sort($a[0]);
            return "<{$m[1]}" . implode('', $a[0]) . '>';
        }, $html);
    }

    public function test_103_imported_pictures_get_the_product_name_as_alt_text(): void
    {
        $html = ProductDescriptionFallback::ensure('Desk "Lamp" & Co', '<p>A bright lamp for every desk in the house.</p>'
            . '<img src="https://a.example/1.jpg"><img alt="" src="https://a.example/2.jpg"><img alt="Side view" src="https://a.example/3.jpg">');

        $this->assertSame(2, substr_count($html, 'alt="Desk &quot;Lamp&quot; &amp; Co"'));
        $this->assertStringContainsString('alt="Side view"', $html);
    }

    public function test_123_picture_addresses_inside_the_own_network_are_never_opened(): void
    {
        Http::fake();
        $compare = (new \ReflectionClass(SupplierPriceCompareService::class))->newInstanceWithoutConstructor();
        $fetch = new \ReflectionMethod($compare, 'fetchImageBytes');
        foreach (['http://127.0.0.1:8000/a.png', 'http://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data/', 'http://192.168.0.1/a.png'] as $url) {
            $this->assertNull($fetch->invoke($compare, $url));
        }

        Schema::dropIfExists('product_image_signatures');
        (require database_path('migrations/2026_11_25_000001_create_product_image_signatures_table.php'))->up();
        $product = $this->makeProduct();
        DB::table('product_images')->insert(['product_id' => $product->id, 'image_path' => 'http://10.0.0.5/a.png', 'is_primary' => 1]);
        $this->assertSame(1, (new ProductImageSearchService())->indexProductSignatures()['failed']);

        Http::assertNothingSent();
    }

    public function test_123_only_real_amazon_sites_are_opened(): void
    {
        $this->assertSame('www.amazon.co.uk', AmazonMarketplace::hostFromUrl('https://smile.amazon.co.uk/dp/B000000001'));
        foreach (['http://amazon.internal/dp/B000000001', 'http://amazon.com.evil.example/dp/B000000001', 'http://notamazon.com/dp/B000000001',
            'http://127.0.0.1/amazon.com/dp/B000000001'] as $url) {
            $this->assertNull(AmazonMarketplace::hostFromUrl($url), $url);
        }

        Http::fake(['*' => Http::response('404', 404)]);
        try {
            app(AmazonScraperService::class)->getProductDetail('http://amazon.internal/dp/B000000001');
        } catch (\Exception $e) {
            // The answer is empty on purpose; only the called address matters here.
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'internal'));
    }
}
