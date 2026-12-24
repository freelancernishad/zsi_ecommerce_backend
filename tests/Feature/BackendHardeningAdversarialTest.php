<?php
namespace Tests\Feature;
use App\Models\Coupon\Coupon;
use App\Services\HtmlSanitizer;
use App\Services\ProductDuplicateGuard;
use App\Support\SafeUrl;
use Illuminate\Http\Request;
use Tests\TestCase;
class BackendHardeningAdversarialTest extends TestCase
{
    public function test_blocked_and_over_90_coupons_never_redeem(): void
    {
        foreach (['MAX95','test94',' SIHABTEST '] as $code) {
            $c = new Coupon(['code'=>$code,'type'=>'percentage','value'=>95,'is_active'=>true]);
            $this->assertFalse($c->isValid(), $code);
        }
        $c = new Coupon(['code'=>'SAVE91','type'=>'percentage','value'=>91,'is_active'=>true]);
        $this->assertFalse($c->isValid());
        $c = new Coupon(['code'=>'SAVE90','type'=>'percentage','value'=>90,'is_active'=>true]);
        $this->assertTrue($c->isValid());
        $this->assertSame(90.0, $c->getDiscountAmount(100));
        $c = new Coupon(['code'=>'X','type'=>'percentage','value'=>100,'is_active'=>true]);
        $this->assertSame(90.0, $c->getDiscountAmount(100)); // cap even if row slips through
    }
    public function test_sanitizer_and_csv_formula_guard(): void
    {
        $html = HtmlSanitizer::clean('<p onclick="x()">Hi</p><script>alert(1)</script><a href="javascript:alert(1)">x</a><img src=x onerror=alert(1)>');
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        foreach (['=2+2','+cmd','-2+2','@SUM(A1)',"\t=2+2"] as $cell) {
            $this->assertStringStartsWith("'", HtmlSanitizer::csvCell($cell));
        }
        $this->assertSame('normal', HtmlSanitizer::csvCell('normal'));
        $this->assertSame(-5, HtmlSanitizer::csvCell(-5));
    }
    public function test_safe_url_rejects_open_redirect_tricks(): void
    {
        $req = Request::create('https://api.goldenmarkstore.com/api/x', 'GET', [], [], [], ['HTTP_X_TENANT_DOMAIN'=>'evil.example','HTTP_ORIGIN'=>'https://evil.example']);
        $this->assertFalse(SafeUrl::isAllowed('https://evil.example/phish', $req));
        $this->assertFalse(SafeUrl::isAllowed('//evil.example/phish', $req));
        $this->assertFalse(SafeUrl::isAllowed('https://goldenmarkstore.com@evil.example/', $req));
        $this->assertFalse(SafeUrl::isAllowed('/\\evil.example', $req));
        $this->assertTrue(SafeUrl::isAllowed('https://goldenmarkstore.com/checkout/success', $req));
        $this->assertTrue(SafeUrl::isAllowed('/checkout/success', $req));
        $this->assertSame('/verify-email', SafeUrl::safePath('https://evil.example/verify-email'));
        $this->assertSame('/verify-email', SafeUrl::safePath('//evil.example'));
    }
    public function test_placeholder_detection(): void
    {
        $this->assertTrue(ProductDuplicateGuard::isPlaceholderName('AliExpress Product'));
        $this->assertFalse(ProductDuplicateGuard::isPlaceholderName('Wireless Noise Cancelling Headphones'));
    }
    public function test_optional_auth_guest_passes_and_garbage_token_rejected(): void
    {
        $mw = new \App\Http\Middleware\OptionalAuthenticateUser();
        $ok = $mw->handle(Request::create('/x'), fn () => response()->json(['ok'=>true]));
        $this->assertSame(200, $ok->getStatusCode());
        $bad = Request::create('/x', 'GET', [], [], [], ['HTTP_AUTHORIZATION'=>'Bearer not-a-jwt']);
        $res = $mw->handle($bad, fn () => response()->json(['ok'=>true]));
        $this->assertSame(401, $res->getStatusCode());
    }
}
