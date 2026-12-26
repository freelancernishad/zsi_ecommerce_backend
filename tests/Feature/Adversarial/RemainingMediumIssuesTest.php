<?php

namespace Tests\Feature\Adversarial;

use App\Models\SupportAndConnect\Ticket\SupportTicket;
use App\Services\FileSystem\FileUploadService;
use App\Support\OtpLimiter;
use App\Support\UploadType;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Audit issues 51, 58, 88, 94, 95 and 96. */
class RemainingMediumIssuesTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Mail::fake();
    }

    private function adminHeaders(): array
    {
        return $this->bearer($this->adminToken($this->makeAdmin(['role' => 'super_admin'])));
    }

    public function test_96_new_codes_do_not_give_new_guesses(): void
    {
        for ($i = 0; $i < OtpLimiter::CODES_PER_HOUR; $i++) {
            $this->assertTrue(OtpLimiter::mayIssue('t', 'A@example.test'));
            $this->assertTrue(OtpLimiter::mayGuess('t', 'a@example.test '));
            $this->assertTrue(OtpLimiter::mayGuess('t', 'a@example.test'));
        }
        $this->assertFalse(OtpLimiter::mayIssue('t', 'a@example.test'));
        $this->assertFalse(OtpLimiter::mayGuess('t', 'a@example.test'));
        $this->assertTrue(OtpLimiter::mayGuess('t', 'b@example.test'));
        $this->assertTrue(OtpLimiter::mayGuess('other', 'a@example.test'));
        OtpLimiter::right('t', 'a@example.test');
        $this->assertTrue(OtpLimiter::mayGuess('t', 'a@example.test'));
    }

    public function test_96_the_same_address_in_two_stores_has_its_own_limit(): void
    {
        config(['tenants.current_database' => 'store_one']);
        for ($i = 0; $i < OtpLimiter::GUESSES_PER_HOUR; $i++) {
            OtpLimiter::mayGuess('t', 'a@example.test');
        }
        $this->assertFalse(OtpLimiter::mayGuess('t', 'a@example.test'));
        config(['tenants.current_database' => 'store_two']);
        $this->assertTrue(OtpLimiter::mayGuess('t', 'a@example.test'));
    }

    public function test_96_the_limit_counts_per_account_and_the_answer_stays_the_same(): void
    {
        $user = $this->makeUser();
        $answers = [];
        for ($i = 0; $i < 7; $i++) {
            // Another visitor address every time: the route limit does not help here.
            $answers[] = $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$i"])
                ->postJson('/api/user/password/otp/send', ['email' => $user->email])->assertOk()->json('message');
        }
        $this->assertCount(1, array_unique($answers));
        $this->assertSame(5, Mail::sent(\App\Mail\PasswordResetMail::class)->count() + Mail::queued(\App\Mail\PasswordResetMail::class)->count());

        for ($i = 0; $i < 12; $i++) {
            DB::table('users')->where('id', $user->id)->update(['otp' => Hash::make('123456'),
                'otp_expires_at' => now()->addMinutes(5), 'otp_purpose' => 'password_reset']);
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$i"])
                ->postJson('/api/user/password/otp/verify', ['email' => $user->email, 'otp' => '000000'])->assertStatus(400);
        }
        DB::table('users')->where('id', $user->id)->update(['otp' => Hash::make('123456'),
            'otp_expires_at' => now()->addMinutes(5), 'otp_purpose' => 'password_reset']);
        $this->postJson('/api/user/password/otp/verify', ['email' => $user->email, 'otp' => '123456'])->assertStatus(400);
    }

    public function test_94_the_confirmation_mail_holds_nothing_the_visitor_wrote(): void
    {
        $html = view('emails.SupportAndConnect.user_received')->render();
        $this->assertStringNotContainsString('$name', $html);
        $this->assertStringContainsString('Hello,', $html);
        $source = file_get_contents(resource_path('views/emails/SupportAndConnect/user_received.blade.php'));
        foreach (['$name', '$subject', '$user_message', '$email'] as $variable) {
            $this->assertStringNotContainsString($variable, $source);
        }
        $rules = (new \App\Http\Requests\Common\SupportAndConnect\ContactMessageSendRequest)->rules();
        $data = ['full_name' => 'A', 'email' => 'a@example.test', 'subject' => 'S', 'message' => 'M'];
        $this->assertTrue(validator($data, $rules)->passes());
        $this->assertFalse(validator(['message' => str_repeat('x', 5001)] + $data, $rules)->passes());
        $this->assertFalse(validator(['subject' => str_repeat('x', 151)] + $data, $rules)->passes());
    }

    public function test_95_media_lists_need_a_login(): void
    {
        $this->getJson('/api/media')->assertNotFound();
        $this->getJson('/api/media/1')->assertNotFound();
        $this->getJson('/api/admin/media')->assertStatus(401);
        $this->getJson('/api/user/media')->assertStatus(401);
    }

    public function test_51_a_category_cannot_be_its_own_parent(): void
    {
        Schema::table('categories', function (Blueprint $t) {
            $t->text('description')->nullable();
            $t->string('status')->default('active');
            $t->boolean('show_on_home')->default(false);
            $t->integer('home_order')->nullable();
        });
        $h = $this->adminHeaders();
        $make = fn (string $name, ?int $parent) => $this->postJson('/api/admin/categories',
            ['name' => $name, 'parent_id' => $parent, 'status' => 'active'], $h)->assertOk()->json('data.id');
        $a = $make('Aaa', null);
        $b = $make('Bbb', $a);
        $c = $make('Ccc', $b);

        foreach ([$a, $b, $c] as $parent) {
            $this->putJson("/api/admin/categories/$a", ['parent_id' => $parent], $h)->assertStatus(422);
        }
        $this->putJson("/api/admin/categories/$c", ['parent_id' => $a], $h)->assertOk();

        foreach (['javascript:alert(1)', 'data:text/html,x', '"><b>'] as $bad) {
            $this->putJson("/api/admin/categories/$a", ['image' => $bad], $h)->assertStatus(422);
        }
        foreach (['https://cdn.example.test/a.png', 'categories/images/a.png', '', '🐶'] as $good) {
            $this->putJson("/api/admin/categories/$a", ['image' => $good], $h)->assertOk();
        }
        $this->putJson("/api/admin/categories/$a", ['description' => '<p>Hi</p><script>x</script>'], $h)->assertOk();
        $this->assertSame('<p>Hi</p>', DB::table('categories')->where('id', $a)->value('description'));

        // Old data with a circle: deleting must end.
        DB::table('categories')->where('id', $a)->update(['parent_id' => $b]);
        $this->deleteJson("/api/admin/categories/$a", [], $h)->assertOk();
        $this->assertSame(0, DB::table('categories')->whereIn('id', [$a, $b, $c])->count());
    }

    public function test_88_uploads_get_their_name_and_type_from_the_file(): void
    {
        Storage::fake('s3');
        config(['AWS_FILE_LOAD_BASE' => 'https://files.example.test']);
        $png = UploadedFile::fake()->image('x.png')->getContent();
        // Real files: Laravel's fake ones tell their type by the name.
        $picture = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($picture, $png);
        $url = (new FileUploadService)->uploadFileToS3(new UploadedFile($picture, 'evil.html', 'text/html', null, true), 'reviews');
        @unlink($picture);
        $this->assertMatchesRegularExpression('#^https://files\.example\.test/reviews/[0-9a-f-]{36}\.png$#', $url);

        $page = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($page, '<html><body>hello</body></html>');
        try {
            UploadType::of(new UploadedFile($page, 'photo.jpg', 'image/jpeg', null, true));
            $this->fail('A web page was accepted as a picture.');
        } catch (ValidationException $e) {
            $this->assertCount(1, Storage::disk('s3')->allFiles());
        } finally {
            @unlink($page);
        }
    }

    public function test_88_ticket_files_are_private(): void
    {
        Storage::fake('local');
        foreach (['support_tickets' => 'user_id', 'support_ticket_replies' => 'support_ticket_id'] as $table => $owner) {
            Schema::dropIfExists($table);
            Schema::create($table, function (Blueprint $t) use ($owner) {
                $t->id(); $t->unsignedBigInteger($owner);
                foreach (['subject', 'message', 'status', 'priority', 'attachment', 'reply'] as $c) { $t->text($c)->nullable(); }
                $t->unsignedBigInteger('admin_id')->nullable(); $t->unsignedBigInteger('reply_id')->nullable();
                if ($owner !== 'user_id') { $t->unsignedBigInteger('user_id')->nullable(); }
                $t->timestamps();
            });
        }
        $user = $this->makeUser();
        $ticket = SupportTicket::create(['user_id' => $user->id, 'subject' => 'S', 'message' => 'M']);
        $reply = $ticket->replies()->create(['reply' => 'R', 'user_id' => $user->id]);
        $reply->saveAttachment(UploadedFile::fake()->image('id card.png'));
        $this->assertStringStartsWith('private:support/', $reply->attachment);

        $url = "support/{$ticket->id}/attachment/{$reply->id}";
        $this->getJson("/api/user/$url")->assertStatus(401);
        $this->getJson("/api/user/$url", $this->bearer($this->userToken($this->makeUser())))->assertStatus(403);
        $this->get("/api/user/$url", $this->bearer($this->userToken($user)))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get("/api/admin/$url", $this->adminHeaders())->assertOk();
        $this->getJson("/api/user/support/{$ticket->id}/attachment", $this->bearer($this->userToken($user)))->assertNotFound();

        // An old public address, or a path to another file, is never read from the private disk.
        Storage::disk('local')->put('amazon_imports/x.json', '{}');
        DB::table('support_ticket_replies')->where('id', $reply->id)->update(['attachment' => 'private:amazon_imports/x.json']);
        $this->getJson("/api/admin/$url", $this->adminHeaders())->assertNotFound();
    }

    public function test_58_scheduler_locks_do_not_follow_the_store_and_end_soon(): void
    {
        foreach (app(Schedule::class)->events() as $event) {
            if ($event->withoutOverlapping) {
                $this->assertLessThanOrEqual(360, $event->expiresAt, (string) $event->description);
                $this->assertSame('file', $event->mutex->store ?? null);
            }
        }
    }

    public function test_58_import_commands_go_back_to_their_store(): void
    {
        Storage::fake('local');
        $before = config('database.connections.mysql.database');
        foreach (['cj:process-bulk-import' => 'cj_imports', 'aliexpress:process-bulk-import' => 'aliexpress_imports',
                  'amazon:process-bulk-import' => 'amazon_imports'] as $command => $folder) {
            Storage::disk('local')->put("$folder/b1.json", json_encode(['batch_id' => 'b1', 'database' => 'second_db',
                'status' => 'pending', 'items' => [], 'pids' => [], 'inputs' => [], 'total' => 0]));
            try {
                $this->artisan($command, ['batchId' => 'b1'])->run();
            } catch (\Throwable $e) {
                // Only the store that is selected afterwards matters here.
            }
            $this->assertSame($before, config('database.connections.mysql.database'), $command);
        }
    }

    public function test_53_photos_can_be_removed_and_the_main_photo_chosen(): void
    {
        $product = $this->makeProduct();
        $other = $this->makeProduct();
        $photo = fn ($p, $main) => \App\Models\ProductImage::create(['product_id' => $p->id, 'image_path' => 'x.jpg', 'is_primary' => $main])->id;
        [$a, $b, $c] = [$photo($product, true), $photo($product, false), $photo($product, false)];
        $foreign = $photo($other, true);
        $save = fn (array $data) => $this->putJson("/api/admin/products/{$product->id}", $data + ['name' => $product->name], $this->adminHeaders())->assertOk();
        $main = fn () => $product->images()->where('is_primary', true)->pluck('id')->all();

        $save(['deleted_image_ids' => [$foreign], 'primary_image_id' => $foreign]);
        $this->assertDatabaseHas('product_images', ['id' => $foreign, 'is_primary' => true]);
        $this->assertSame([$a], $main());

        $save(['primary_image_id' => $c]);
        $this->assertSame([$c], $main());

        // Removing the main photo gives the place to another one.
        $save(['deleted_image_ids' => [$c]]);
        $this->assertDatabaseMissing('product_images', ['id' => $c]);
        $this->assertSame([$a], $main());
        $this->assertSame(2, $product->images()->count());
    }

    public function test_82_files_carry_the_name_of_the_own_store(): void
    {
        DB::table('site_settings')->insert(['key' => 'store_name', 'value' => json_encode('Pet Shop'), 'group' => 'general', 'created_at' => now(), 'updated_at' => now()]);
        $payment = new \App\Models\QuickPayment(['amount' => 5, 'currency' => 'USD', 'status' => 'completed']);
        $payment->id = 1;
        $payment->created_at = $payment->updated_at = now();

        foreach (['payment.quick-invoice', 'payment.quick-invoice-pdf'] as $view) {
            $html = view($view, ['payment' => $payment])->render();
            $this->assertStringContainsString('Pet Shop Official', $html);
            $this->assertStringNotContainsStringIgnoringCase('goldenmark', $html);
        }
    }
}
