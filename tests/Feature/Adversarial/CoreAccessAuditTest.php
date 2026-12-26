<?php
namespace Tests\Feature\Adversarial;

use App\Models\Admin;
use App\Models\SupportAndConnect\Ticket\SupportTicket;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Audit of 2026-12-25: who may see and change what (login, roles, tickets, media, blog). */
class CoreAccessAuditTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Cache::flush();
        Cache::store('file')->flush();
        Mail::fake();
    }

    private function makeTicketTables(): void
    {
        Schema::dropIfExists('support_ticket_replies');
        Schema::create('support_ticket_replies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('support_ticket_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->unsignedBigInteger('reply_id')->nullable();
            $t->text('reply');
            $t->string('attachment')->nullable();
            $t->timestamps();
        });
    }

    /** 126: the customer sees "Support team", never the account of the staff member. */
    public function test_customers_do_not_see_the_account_of_support_staff(): void
    {
        $this->makeTicketTables();
        $user = $this->makeUser();
        $admin = $this->makeAdmin(['name' => 'Real Name', 'email' => 'staff-login@example.com', 'username' => 'staffuser']);
        $ticket = SupportTicket::create(['user_id' => $user->id, 'subject' => 'Help', 'message' => 'Where is my order?', 'status' => 'open']);
        $other = SupportTicket::create(['user_id' => $this->makeUser()->id, 'subject' => 'Other', 'message' => 'x', 'status' => 'open']);
        $uh = $this->bearer($this->userToken($user));
        $ah = $this->bearer($this->adminToken($admin));

        $this->postJson("/api/admin/support/{$ticket->id}/reply", ['reply' => 'On its way', 'status' => 'replay'], $ah)->assertOk();
        $first = DB::table('support_ticket_replies')->where('support_ticket_id', $ticket->id)->value('id');
        $foreign = DB::table('support_ticket_replies')->insertGetId(['support_ticket_id' => $other->id, 'reply' => 'x', 'admin_id' => $admin->id]);

        foreach (['/api/user/support', "/api/user/support/{$ticket->id}"] as $url) {
            $body = $this->getJson($url, $uh)->assertOk()->getContent();
            $this->assertStringContainsString('Support team', $body, $url);
            foreach (['staff-login@example.com', 'staffuser', 'Real Name', 'super_admin'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, $url);
            }
        }
        // Staff still see who answered.
        $this->assertStringContainsString('Real Name', $this->getJson("/api/admin/support/{$ticket->id}", $ah)->assertOk()->getContent());

        // A customer answers a message of the same ticket, without a status.
        $this->postJson("/api/user/support/{$ticket->id}/reply", ['reply' => 'Thanks', 'reply_id' => $first], $uh)->assertOk();
        $this->postJson("/api/user/support/{$ticket->id}/reply", ['reply' => 'Thanks', 'reply_id' => $foreign], $uh)->assertStatus(422);
        $this->postJson("/api/admin/support/{$ticket->id}/reply", ['reply' => 'No status'], $ah)->assertStatus(422);
    }

    /** 124: no role means the lowest rights, not the highest. */
    public function test_an_admin_without_a_role_has_the_lowest_rights(): void
    {
        $h = $this->bearer($this->adminToken($this->makeAdmin(['role' => null])));
        foreach (['/api/admin/orders', '/api/admin/users', '/api/admin/support'] as $url) {
            $this->getJson($url, $h)->assertStatus(403);
        }
        $this->postJson('/api/auth/admin/register', ['name' => 'X', 'email' => 'x2@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'], $h)->assertStatus(403);
        $this->getJson('/api/auth/admin/me', $h)->assertOk();
    }

    /** 124: the update writes down the role existing admins have today; new rows start at the bottom. */
    public function test_the_role_update_keeps_existing_admins_and_lowers_the_default(): void
    {
        $legacy = $this->makeAdmin(['role' => null]);
        $cashier = $this->makeAdmin(['role' => 'cashier']);
        $migration = require database_path('migrations/2026_12_31_000011_make_cashier_the_default_admin_role.php');
        $migration->up();
        $migration->up();

        $this->assertSame('super_admin', $legacy->fresh()->role);
        $this->assertSame('cashier', $cashier->fresh()->role);
        $id = DB::table('admins')->insertGetId(['name' => 'New', 'email' => 'new-admin@example.com', 'password' => 'x']);
        $this->assertSame('cashier', DB::table('admins')->where('id', $id)->value('role'));
        $this->assertSame('cashier', Admin::find($id)->roleName());
        $migration->down();
    }

    /** 49, 98 */
    public function test_the_public_sees_only_live_blog_posts(): void
    {
        foreach (['blog_category_blog_post', 'blog_posts', 'blog_categories', 'blog_authors'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('blog_authors', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->timestamps(); });
        Schema::create('blog_categories', function (Blueprint $t) {
            $t->id(); $t->string('name')->nullable(); $t->string('slug'); $t->unsignedBigInteger('parent_id')->nullable(); $t->timestamps();
        });
        Schema::create('blog_category_blog_post', function (Blueprint $t) { $t->unsignedBigInteger('blog_post_id'); $t->unsignedBigInteger('blog_category_id'); });
        Schema::create('blog_posts', function (Blueprint $t) {
            $t->id(); $t->string('title'); $t->string('slug'); $t->text('content')->nullable(); $t->unsignedBigInteger('author_id')->nullable();
            $t->string('status'); $t->date('published_at')->nullable(); $t->integer('views')->default(0); $t->timestamps();
        });
        DB::table('blog_categories')->insert(['id' => 1, 'name' => 'News', 'slug' => 'news']);
        $day = fn (int $n) => now()->addDays($n)->toDateString();
        $posts = ['live' => ['published', $day(-1)], 'today' => ['published', $day(0)], 'undated' => ['published', null], 'due' => ['scheduled', $day(-1)],
            'draft' => ['draft', $day(-1)], 'later' => ['published', $day(2)], 'planned' => ['scheduled', $day(2)], 'planned-undated' => ['scheduled', null], 'old' => ['archived', $day(-1)]];
        foreach ($posts as $slug => [$status, $date]) {
            $id = DB::table('blog_posts')->insertGetId(['title' => $slug, 'slug' => $slug, 'status' => $status, 'published_at' => $date]);
            DB::table('blog_category_blog_post')->insert(['blog_post_id' => $id, 'blog_category_id' => 1]);
        }
        $open = ['due', 'live', 'today', 'undated'];
        $admin = $this->bearer($this->adminToken($this->makeAdmin()));
        $slugs = fn (string $url, array $h = []) => collect($this->getJson($url, $h)->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();

        foreach (['', '/by-category/with-child-articles?slug=news', '/by-category/with-child-articles?category_id=1'] as $list) {
            $this->assertSame($open, $slugs('/api/blogs/articles' . $list), $list);
        }
        $this->assertCount(9, $slugs('/api/admin/blogs/articles', $admin));
        // 81: one answer never holds more than 200 articles, and page 2 gives the rest.
        $rows = collect(range(1, 205))->map(fn ($n) => ['title' => "n{$n}", 'slug' => "n{$n}", 'status' => 'published', 'published_at' => $day(-3)])->all();
        DB::table('blog_posts')->insert($rows);
        $this->assertCount(200, $slugs('/api/blogs/articles'));
        $this->assertCount(200, $slugs('/api/blogs/articles?limit=100000'));
        $this->assertCount(9, $slugs('/api/blogs/articles?page=2'));
        $this->assertCount(4, $slugs('/api/blogs/articles?limit=4'));
        $this->assertCount(214, $slugs('/api/admin/blogs/articles', $admin));
        DB::table('blog_posts')->where('slug', 'like', 'n%')->delete();
        foreach (DB::table('blog_posts')->pluck('slug', 'id') as $id => $slug) {
            $status = in_array($slug, $open, true) ? 200 : 404;
            $this->getJson("/api/blogs/articles/{$id}")->assertStatus($status);
            $this->getJson("/api/blogs/articles/{$slug}")->assertStatus($status);
            $this->getJson("/api/blogs/articles/slug/{$slug}")->assertStatus($status);
            $this->getJson("/api/admin/blogs/articles/{$id}", $admin)->assertOk();
        }
        $this->assertSame(4, app(\App\Services\TenantSitemapService::class)->sectionCount('blog'));
        $this->assertSame(4, $this->getJson('/api/blogs/categories/all/list')->json('data.0.posts_count'));
    }

    /** 57 */
    public function test_a_failed_country_list_is_not_kept(): void
    {
        $answer = null;
        \Illuminate\Support\Facades\Http::fake(function () use (&$answer) { return $answer; });
        $answer = \Illuminate\Support\Facades\Http::response('down', 500);
        $this->getJson('/api/common/countries')->assertStatus(503);

        $answer = \Illuminate\Support\Facades\Http::response(['data' => [['name' => 'Bangladesh', 'Iso2' => 'BD']]]);
        $this->travel(2)->minutes();
        $this->getJson('/api/common/countries')->assertOk()->assertJsonPath('data.0.Iso2', 'BD');

        // Down again a day later: the last good list is still served.
        $answer = \Illuminate\Support\Facades\Http::response('down', 500);
        $this->travel(2)->days();
        $this->getJson('/api/common/countries')->assertOk()->assertJsonPath('data.0.Iso2', 'BD');
    }

    /** 84 */
    public function test_only_a_super_admin_changes_the_email_of_a_customer(): void
    {
        $user = $this->makeUser(['email' => 'customer@example.com']);
        $admin = $this->bearer($this->adminToken($this->makeAdmin(['role' => 'admin'])));
        $this->patchJson("/api/admin/user/{$user->id}", ['email' => 'mine@example.com', 'name' => 'X'], $admin)->assertStatus(403);
        $this->assertSame('customer@example.com', $user->fresh()->email);
        $this->assertNotSame('X', $user->fresh()->name);

        // The form sends the unchanged address too.
        $this->patchJson("/api/admin/user/{$user->id}", ['email' => 'customer@example.com', 'name' => 'New', 'role' => 'admin'], $admin)->assertOk();
        $this->assertSame(['New', 'user'], [$user->fresh()->name, $user->fresh()->role]);

        $super = $this->bearer($this->adminToken($this->makeAdmin()));
        $this->patchJson("/api/admin/user/{$user->id}", ['email' => 'new@example.com'], $super)->assertOk();
        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    /** 87 */
    public function test_a_password_reset_by_staff_ends_the_old_logins(): void
    {
        $user = $this->makeUser();
        $old = $this->bearer($this->userToken($user));
        $this->getJson('/api/user/orders', $old)->assertOk();
        $super = $this->bearer($this->adminToken($this->makeAdmin()));
        $this->travel(5)->seconds();
        $this->patchJson("/api/admin/users/{$user->id}/reset-password", ['password' => ''], $super)->assertOk();
        $this->getJson('/api/user/orders', $old)->assertStatus(401);
        $this->travel(5)->seconds();
        $this->getJson('/api/user/orders', $this->bearer($this->userToken($user->fresh())))->assertOk();
    }

    /** 115 */
    public function test_the_customer_list_takes_only_known_sort_columns(): void
    {
        $this->makeUser(); $this->makeUser();
        $super = $this->bearer($this->adminToken($this->makeAdmin()));
        foreach (['sort_by=password', 'sort_by=nothing&sort_order=up', 'sort_by[]=id&per_page=0', 'sort_by=total_spent_sum&sort_order=asc'] as $query) {
            $this->getJson('/api/admin/users?' . $query, $super)->assertOk();
        }
        $this->assertStringContainsString('"per_page":100', $this->getJson('/api/admin/users?per_page=999999', $super)->getContent());
    }

    /** 85 */
    public function test_a_receipt_link_opens_only_in_its_own_store(): void
    {
        $payment = \App\Models\QuickPayment::create(['name' => 'Ann', 'email' => 'ann@example.com', 'amount' => 5, 'currency' => 'USD', 'status' => 'completed']);
        $url = "/api/quick-payments/invoice/{$payment->id}";
        $token = \App\Http\Controllers\QuickPaymentController::receiptToken($payment);
        config(['tenants.current_database' => 'testdb_pet']);
        $foreign = \App\Http\Controllers\QuickPaymentController::receiptToken($payment);
        config(['tenants.current_database' => 'testdb_goldenmark']);

        $this->get("{$url}?token={$token}")->assertOk();
        $this->get("{$url}?token={$foreign}")->assertStatus(401);
        $admin = $this->makeAdmin();
        $this->get($url, $this->bearer($this->adminToken($admin)))->assertOk();
        $this->get($url, $this->bearer($this->adminToken($admin, 'testdb_pet')))->assertStatus(401);
        $this->get($url, $this->bearer($this->adminToken($this->makeAdmin(['role' => 'cashier']))))->assertStatus(401);
    }

    /** 71 */
    public function test_missing_migrations_are_shown_and_run_store_by_store(): void
    {
        $dir = 'storage/framework/testing/core-migrations-' . uniqid();
        mkdir(base_path($dir), 0777, true);
        $head = '<?php use Illuminate\Support\Facades\Schema; return new class extends Illuminate\Database\Migrations\Migration { public function up(): void { ';
        file_put_contents(base_path("{$dir}/2026_01_01_000001_one.php"), $head . "Schema::create('one', fn (\$t) => \$t->id()); } };");
        file_put_contents(base_path("{$dir}/2026_01_01_000002_two.php"), $head . "if (Schema::hasTable('broken')) { throw new Exception('Stop here'); } Schema::create('two', fn (\$t) => \$t->id()); } };");
        $stores = array_map(fn ($n) => base_path("{$dir}/{$n}.sqlite"), ['a', 'b', 'c']);
        array_map('touch', $stores);
        (new \PDO('sqlite:' . $stores[1]))->exec('create table broken (id integer)');
        $has = fn (int $i, string $table) => (bool) (new \PDO('sqlite:' . $stores[$i]))->query("select 1 from sqlite_master where name='{$table}'")->fetch();
        config(['tenants.domains' => ['a.test' => $stores[0], 'b.test' => $stores[1], 'c.test' => $stores[2]], 'tenants.fallback' => $stores[0],
            'tenants.original_default_database' => $stores[0], 'database.connections.mysql' => ['driver' => 'sqlite', 'database' => $stores[0], 'prefix' => '']]);

        try {
            $this->artisan('tenants:pending', ['--path' => $dir])->expectsOutputToContain('2026_01_01_000002_two')->assertExitCode(0);
            $this->assertFalse($has(0, 'one'));

            $this->artisan('tenants:pending', ['--path' => $dir, '--run' => true])->expectsOutputToContain('Stopped at')->assertExitCode(1);
            $this->assertSame([true, true, false, false], [$has(0, 'two'), $has(1, 'one'), $has(1, 'two'), $has(2, 'one')]);
        } finally {
            DB::purge('mysql');
            gc_collect_cycles();
            foreach (glob(base_path($dir) . '/*') as $file) {
                @unlink($file);
            }
            @rmdir(base_path($dir));
        }
    }

    public function test_a_visitor_cannot_learn_which_ids_exist(): void
    {
        foreach (['admin/brands/999999', 'admin/email-templates/999999', 'user/support/999999'] as $path) {
            $this->getJson("/api/$path")->assertUnauthorized();
        }
    }
}
