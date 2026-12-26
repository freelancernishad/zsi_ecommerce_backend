<?php

namespace Tests\Feature;

use Alibaba\Jobs\ProcessAlibabaBulkImportJob;
use Alibaba\Services\AlibabaImportService;
use App\Jobs\CompleteAmazonVariantSyncJob;
use App\Jobs\Middleware\RunInStoreDatabase;
use App\Jobs\RunAmazonSmartSyncJob;
use App\Jobs\SendBulkEmail;
use App\Mail\DynamicEmail;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Services\TenantDatabaseManager;
use CjDropshipping\Jobs\ProcessCjBulkImportJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionClass;
use Tests\TestCase;
use Walmart\Jobs\ProcessWalmartBulkImportJob;

/** Audit issue 37: the background jobs of every store run, each with its own store's database. */
class BackgroundJobStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.mysql.database' => 'main_db',
            'tenants.current_database' => 'main_db',
            'tenants.original_default_database' => 'main_db',
        ]);
        foreach (['site_settings', 'system_settings'] as $name) {
            Schema::dropIfExists($name);
            Schema::create($name, function (Blueprint $t) {
                $t->id(); $t->string('key')->unique(); $t->text('value')->nullable(); $t->string('group')->nullable();
                $t->string('type')->nullable(); $t->boolean('is_active')->default(true); $t->timestamps();
            });
        }
        Schema::dropIfExists('email_logs');
        Schema::create('email_logs', function (Blueprint $t) {
            $t->id(); $t->string('recipient'); $t->string('subject')->nullable(); $t->string('status')->default('sent');
            $t->unsignedBigInteger('template_id')->nullable(); $t->timestamps();
        });
        Storage::fake('local');
    }

    private function store(): string
    {
        return (string) config('database.connections.mysql.database');
    }

    public function test_the_queue_stays_on_the_main_database(): void
    {
        $before = [$_SERVER, $_ENV];
        try {
            foreach (['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'main_db'] as $key => $value) {
                $_SERVER[$key] = $_ENV[$key] = $value;
            }
            $queue = require config_path('queue.php');
            $database = require config_path('database.php');
        } finally {
            [$_SERVER, $_ENV] = $before;
        }

        $this->assertSame('queue', $queue['connections']['database']['connection']);
        $this->assertSame('queue', $queue['failed']['database']);
        $this->assertSame('queue', $queue['batching']['database']);
        $this->assertSame('main_db', $database['connections']['queue']['database']);

        TenantDatabaseManager::switchToDatabase('second_db');
        $this->assertSame('second_db', $this->store());
        $this->assertNotSame('second_db', config('database.connections.queue.database'));
    }

    public function test_every_job_runs_in_its_store_and_no_job_is_started_twice(): void
    {
        $classes = [
            SendBulkEmail::class, RunAmazonSmartSyncJob::class, CompleteAmazonVariantSyncJob::class,
            ProcessCjBulkImportJob::class, ProcessWalmartBulkImportJob::class, ProcessAlibabaBulkImportJob::class,
        ];
        foreach ($classes as $class) {
            $job = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            $this->assertTrue(method_exists($job, 'middleware'), $class);
            $this->assertLessThan(config('queue.connections.database.retry_after'), $job->timeout, $class);
        }
    }

    public function test_settings_and_database_of_a_store_do_not_reach_the_next_job(): void
    {
        config(['app.name' => 'Main']);
        $seen = (new RunInStoreDatabase('second_db'))->handle(new \stdClass(), function () {
            config(['app.name' => 'Second']);

            return $this->store();
        });

        $this->assertSame('second_db', $seen);
        $this->assertSame('main_db', $this->store());
        $this->assertSame('Main', config('app.name'));
    }

    public function test_bulk_email_makes_one_job_per_recipient_for_the_store(): void
    {
        Schema::dropIfExists('email_templates');
        Schema::create('email_templates', function (Blueprint $t) {
            $t->id(); $t->string('name')->nullable(); $t->string('subject'); $t->text('content_html'); $t->timestamps();
        });
        $template = new EmailTemplate();
        $template->forceFill(['name' => 'T', 'subject' => 'Hi', 'content_html' => '<p>Hi</p>'])->save();
        TenantDatabaseManager::switchToDatabase('second_db');
        Queue::fake();

        app(\App\Http\Controllers\Admins\EmailSenderController::class)->send(new Request([
            'template_id' => $template->id, 'manual_emails' => 'a@example.com, b@example.com, a@example.com',
        ]));

        Queue::assertPushed(SendBulkEmail::class, 2);
        foreach (['a@example.com', 'b@example.com'] as $email) {
            Queue::assertPushed(SendBulkEmail::class, fn ($job) => $job->recipient['email'] === $email && $job->tenantDatabase === 'second_db');
        }
    }

    public function test_a_failed_email_is_logged_in_its_store(): void
    {
        $store = null;
        EmailLog::creating(function () use (&$store) { $store = $this->store(); });
        (new SendBulkEmail(['email' => 'a@example.com'], 'Hi', 'x', null, 'second_db'))->failed(null);

        $this->assertSame('second_db', $store);
        $this->assertSame('failed', EmailLog::first()->status);
    }

    public function test_a_log_error_does_not_send_the_email_again(): void
    {
        Mail::fake();
        Schema::drop('email_logs');
        dispatch_sync(new SendBulkEmail(['email' => 'a@example.com'], 'Hi', 'x', null, 'second_db'));

        Mail::assertSent(DynamicEmail::class, 1);
    }

    public function test_a_job_queued_by_the_old_version_sends_nothing(): void
    {
        Mail::fake();
        $new = serialize(new SendBulkEmail(['email' => 'a@example.com'], 'Hi', 'x', null, 'second_db'));
        // The old class had "recipients" (a list) and no "recipient".
        $old = str_replace('s:9:"recipient";', 's:10:"recipients";', $new, $count);
        $this->assertSame(1, $count);
        $job = @unserialize($old);
        $this->assertNull($job->recipient);
        dispatch_sync($job);

        Mail::assertNothingSent();
        $this->assertSame(0, EmailLog::count());
    }

    private function batch(array $extra = []): string
    {
        Storage::disk('local')->put('alibaba_imports/alb_test.json', json_encode($extra + [
            'batch_id' => 'alb_test', 'database' => 'second_db', 'status' => 'pending', 'category_id' => 3,
            'items' => [
                ['product_id_or_url' => '1', 'status' => 'completed', 'product_id' => 11],
                ['product_id_or_url' => '2', 'status' => 'pending'],
                ['product_id_or_url' => '3', 'status' => 'pending'],
            ],
        ]));

        return 'alb_test';
    }

    private function saved(): array
    {
        return json_decode(Storage::disk('local')->get('alibaba_imports/alb_test.json'), true);
    }

    public function test_alibaba_import_uses_the_store_of_the_batch_and_skips_finished_items(): void
    {
        $seen = null;
        $service = Mockery::mock(AlibabaImportService::class);
        $service->shouldReceive('bulkImportProducts')->once()->andReturnUsing(
            function ($items, $margin, $category, $stock, $status, $progress) use (&$seen) {
                $seen = [$items, $category, $this->store()];
                $progress(1, 2, ['product_id_or_url' => '2', 'status' => 'completed', 'product_id' => 12]);
                $progress(2, 2, ['product_id_or_url' => '3', 'status' => 'failed', 'error' => 'x']);

                return [];
            }
        );
        $this->app->instance(AlibabaImportService::class, $service);

        ProcessAlibabaBulkImportJob::dispatchSync($this->batch());
        // The scheduler finds the batch as well: nothing is imported twice.
        ProcessAlibabaBulkImportJob::dispatchSync('alb_test');

        $this->assertSame([['2', '3'], 3, 'second_db'], $seen);
        $this->assertSame('main_db', $this->store());
        $saved = $this->saved();
        $this->assertSame('completed', $saved['status']);
        $this->assertSame([2, 1, 3], [$saved['successful_count'], $saved['failed_count'], $saved['processed_count']]);
        $this->assertSame([11, 12], [$saved['items'][0]['product_id'], $saved['items'][1]['product_id']]);
    }

    public function test_alibaba_error_text_stays_in_the_log(): void
    {
        $service = Mockery::mock(AlibabaImportService::class);
        $service->shouldReceive('bulkImportProducts')->andThrow(new \RuntimeException('SQLSTATE secret'));
        $this->app->instance(AlibabaImportService::class, $service);

        ProcessAlibabaBulkImportJob::dispatchSync($this->batch());

        $this->assertSame('failed', $this->saved()['status']);
        $this->assertStringNotContainsString('SQLSTATE', $this->saved()['error']);
    }

    public function test_the_scheduler_starts_a_worker_only_for_the_database_queue(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'queue:work'));
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        config(['queue.default' => 'sync']);
        $this->assertFalse($event->filtersPass($this->app));
        config(['queue.default' => 'database']);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
