<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserPaymentMethod;
use App\Services\Gateways\StripeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentMethodDeduplicationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('user_payment_methods');
        Schema::dropIfExists('site_settings');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('stripe_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // Original production schema: no card_fingerprint column, no unique index on stripe_payment_method_id
        Schema::create('user_payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('stripe_payment_method_id')->nullable();
            $table->string('type');
            $table->string('brand')->nullable();
            $table->string('brand_icon')->nullable();
            $table->string('last4', 4);
            $table->string('expiry_date');
            $table->string('cardholder_name');
            $table->boolean('is_default')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    protected function makeFakeStripePm(
        string $id,
        ?string $fingerprint = 'fp_test_card_1',
        string $brand = 'visa',
        string $last4 = '4242',
        int $expMonth = 10,
        int $expYear = 2028,
        string $name = 'Test Customer'
    ): object {
        return (object) [
            'id' => $id,
            'type' => 'card',
            'card' => (object) [
                'brand' => $brand,
                'last4' => $last4,
                'exp_month' => $expMonth,
                'exp_year' => $expYear,
                'fingerprint' => $fingerprint,
            ],
            'billing_details' => (object) [
                'name' => $name,
            ],
        ];
    }

    protected function makeFakeStripeService(): object
    {
        return new class extends StripeService {
            public array $deletedCardIds = [];
            public array $defaultSetCalls = [];

            public function deleteCard(string $paymentMethodId)
            {
                $this->deletedCardIds[] = $paymentMethodId;
                return (object) ['id' => $paymentMethodId, 'deleted' => true];
            }

            public function setDefaultPaymentMethod(User $user, string $paymentMethodId)
            {
                $this->defaultSetCalls[] = [$user->id, $paymentMethodId];
                return (object) ['id' => $user->stripe_id];
            }
        };
    }

    public function test_syncing_same_payment_method_twice_creates_only_one_row(): void
    {
        $user = User::create([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'stripe_id' => 'cus_test_001',
        ]);

        $service = $this->makeFakeStripeService();
        $pm = $this->makeFakeStripePm('pm_test_card_1');

        $first = $service->syncPaymentMethod($user, $pm, true);
        $second = $service->syncPaymentMethod($user, $pm, true);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, UserPaymentMethod::where('user_id', $user->id)->count());

        $saved = UserPaymentMethod::where('user_id', $user->id)->first();
        $this->assertSame('pm_test_card_1', $saved->stripe_payment_method_id);
        $this->assertTrue((bool) $saved->is_default);
        $this->assertEmpty($service->deletedCardIds);
    }

    public function test_syncing_new_pm_for_same_card_with_replace_true_updates_in_place_and_detaches_old(): void
    {
        $user = User::create([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'stripe_id' => 'cus_test_001',
        ]);

        $service = $this->makeFakeStripeService();

        $pm1 = $this->makeFakeStripePm('pm_old_111', 'fp_shared_card');
        $service->syncPaymentMethod($user, $pm1, true);

        $pm2 = $this->makeFakeStripePm('pm_new_222', 'fp_shared_card');
        $updated = $service->syncPaymentMethod($user, $pm2, true);

        $this->assertSame(1, UserPaymentMethod::where('user_id', $user->id)->count());
        $this->assertSame('pm_new_222', $updated->stripe_payment_method_id);
        $this->assertTrue((bool) $updated->is_default);
        $this->assertSame(['pm_old_111'], $service->deletedCardIds);
        $this->assertSame([[$user->id, 'pm_new_222']], $service->defaultSetCalls);
    }

    public function test_syncing_older_duplicate_with_replace_false_does_not_overwrite_or_duplicate(): void
    {
        $user = User::create([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'stripe_id' => 'cus_test_001',
        ]);

        $service = $this->makeFakeStripeService();

        $pmNew = $this->makeFakeStripePm('pm_new_222', 'fp_shared_card');
        $service->syncPaymentMethod($user, $pmNew, true);

        $pmOld = $this->makeFakeStripePm('pm_old_111', 'fp_shared_card');
        $result = $service->syncPaymentMethod($user, $pmOld, false);

        $this->assertSame(1, UserPaymentMethod::where('user_id', $user->id)->count());
        $this->assertSame('pm_new_222', $result->stripe_payment_method_id);
        $this->assertEmpty($service->deletedCardIds);
    }

    public function test_deduplicate_user_payment_methods_cleans_existing_duplicates_and_normalizes_defaults(): void
    {
        $user = User::create([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'stripe_id' => 'cus_test_001',
        ]);

        // Simulate duplicate rows with the same Stripe PaymentMethod ID and multiple defaults
        DB::table('user_payment_methods')->insert([
            [
                'user_id' => $user->id,
                'stripe_payment_method_id' => 'pm_test_card_1',
                'type' => 'visa',
                'brand' => 'visa',
                'last4' => '4242',
                'expiry_date' => '10/28',
                'cardholder_name' => 'Test Customer',
                'is_default' => 1,
                'created_at' => '2026-11-29 10:29:57',
                'updated_at' => '2026-11-29 10:29:57',
            ],
            [
                'user_id' => $user->id,
                'stripe_payment_method_id' => 'pm_test_card_1',
                'type' => 'visa',
                'brand' => 'visa',
                'last4' => '4242',
                'expiry_date' => '10/28',
                'cardholder_name' => 'Test Customer',
                'is_default' => 1,
                'created_at' => '2026-11-29 10:29:57',
                'updated_at' => '2026-11-29 10:29:57',
            ],
            [
                'user_id' => $user->id,
                'stripe_payment_method_id' => 'pm_other_card',
                'type' => 'mastercard',
                'brand' => 'mastercard',
                'last4' => '4444',
                'expiry_date' => '12/29',
                'cardholder_name' => 'Test Customer',
                'is_default' => 1,
                'created_at' => '2026-11-30 10:00:00',
                'updated_at' => '2026-11-30 10:00:00',
            ],
        ]);

        $service = $this->makeFakeStripeService();
        $deleted = $service->deduplicateUserPaymentMethods($user->id);

        $this->assertSame(1, $deleted);

        $rows = UserPaymentMethod::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(
            1,
            UserPaymentMethod::where('user_id', $user->id)->where('is_default', true)->count()
        );
    }

    public function test_deduplicate_stripe_cards_filters_duplicate_fingerprints_and_card_attributes(): void
    {
        $service = $this->makeFakeStripeService();

        $pms = [
            $this->makeFakeStripePm('pm_1', 'fp_a', 'visa', '4242', 10, 2028),
            $this->makeFakeStripePm('pm_2', 'fp_a', 'visa', '4242', 10, 2028),
            $this->makeFakeStripePm('pm_3', null, 'mastercard', '4444', 12, 2029),
            $this->makeFakeStripePm('pm_4', null, 'mastercard', '4444', 12, 2029),
            $this->makeFakeStripePm('pm_5', 'fp_b', 'amex', '0005', 5, 2030),
        ];

        $unique = $service->deduplicateStripeCards($pms);

        $this->assertCount(3, $unique);
        $this->assertSame(['pm_1', 'pm_3', 'pm_5'], array_map(fn ($pm) => $pm->id, $unique));
    }
}
