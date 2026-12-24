<?php

namespace Tests\Feature\Adversarial;

use App\Models\Product;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every import source has its own tax switch, and the switch decides what the shopper pays. */
class TaxSourceTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        // No Stripe key: the local tax table is used.
        config(['services.stripe.secret' => null]);
        SiteSetting::where('key', 'stripe_secret_key')->delete();
        DB::table('taxes')->insert(['country' => 'United States', 'state' => 'New York', 'tax_rate' => 10]);
    }

    public static function sources(): array
    {
        return array_combine(Product::TAX_SOURCES, array_map(fn ($s) => [$s], Product::TAX_SOURCES));
    }

    private function taxFor(string $source): float
    {
        $product = $this->makeProduct(['import_source' => $source]);
        $r = $this->postJson('/api/payment/stripe/calculate-tax', [
            'amount' => 50,
            'address_data' => ['country' => 'United States', 'state' => 'New York', 'postalCode' => '10118'],
            'items' => [['product_id' => $product->id, 'price' => 50, 'quantity' => 1]],
        ])->assertOk();

        return (float) ($r->json('tax_amount') ?? $r->json('data.tax_amount'));
    }

    #[DataProvider('sources')]
    public function test_switch_saved_by_the_admin_decides_the_tax(string $source): void
    {
        $this->assertSame($source === 'manual' ? 5.0 : 0.0, $this->taxFor($source), 'before anything is saved');

        $admin = $this->bearer($this->adminToken($this->makeAdmin()));
        foreach (['1' => 5.0, '0' => 0.0] as $value => $expected) {
            $this->postJson('/api/admin/settings/site-settings/update',
                ['group' => 'tax_sources', 'settings' => ['tax_source_' . $source => (string) $value]], $admin)->assertOk();
            $this->assertSame($expected, $this->taxFor($source), "switch $value");
        }
    }

    public function test_every_import_source_used_in_the_code_has_a_switch(): void
    {
        $found = [];
        foreach (['app', 'amazon', 'aliexpress', 'alibaba', 'cjdropshipping', 'walmart'] as $dir) {
            if (!is_dir(base_path($dir))) continue;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php' || $file->getFilename() === 'ProductsExport.php') continue;
                preg_match_all("/'import_source'\s*=>\s*'([a-z_]+)'/", file_get_contents($file->getPathname()), $m);
                $found = array_merge($found, $m[1]);
            }
        }
        $this->assertNotEmpty($found);
        $this->assertSame([], array_values(array_diff(array_unique($found), Product::TAX_SOURCES)));
    }
}
