<?php

namespace App\Jobs;

use App\Jobs\Middleware\RunInStoreDatabase;
use App\Mail\DynamicEmail;
use App\Models\EmailLog;
use App\Services\TenantDatabaseManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * One e-mail of a bulk mailing. Each recipient has an own job: a bad address does not stop the
 * others, and a retry does not send again to people who already got the message.
 */
class SendBulkEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 120;

    /** @var array{email: string, name?: ?string}|null */
    public ?array $recipient = null;
    public $subject;
    public $content;
    public $templateId;
    public ?string $tenantDatabase = null;

    public function __construct(array $recipient, $subject, $content, $templateId = null, ?string $tenantDatabase = null)
    {
        $this->recipient = $recipient;
        $this->subject = $subject;
        $this->content = $content;
        $this->templateId = $templateId;
        $this->tenantDatabase = $tenantDatabase ?: TenantDatabaseManager::currentDatabase();
    }

    public function middleware(): array
    {
        return [new RunInStoreDatabase($this->tenantDatabase)];
    }

    public function backoff(): array
    {
        return [60, 600];
    }

    public function handle(): void
    {
        if ($this->recipient === null) {
            // Queued by the old version (one job for the whole list), possibly months ago.
            Log::warning('An old bulk e-mail job was dropped without sending.', ['subject' => $this->subject]);

            return;
        }

        Mail::to($this->recipient['email'])
            ->send(new DynamicEmail($this->subject, $this->content, ['name' => $this->recipient['name'] ?? '']));

        try {
            $this->log('sent');
        } catch (Throwable $e) {
            // The message is out: failing now would send it again.
            Log::error('Bulk e-mail sent but not logged: ' . $e->getMessage());
        }
    }

    public function failed(?Throwable $e): void
    {
        if ($this->recipient !== null) {
            TenantDatabaseManager::runInDatabase($this->tenantDatabase, fn () => $this->log('failed'));
        }
    }

    private function log(string $status): void
    {
        EmailLog::create([
            'recipient' => $this->recipient['email'],
            'subject' => $this->subject,
            'status' => $status,
            'template_id' => $this->templateId,
        ]);
    }
}
