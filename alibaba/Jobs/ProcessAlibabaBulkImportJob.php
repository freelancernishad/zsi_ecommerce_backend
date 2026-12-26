<?php

namespace Alibaba\Jobs;

use Alibaba\Services\AlibabaImportService;
use App\Jobs\Middleware\RunInStoreDatabase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessAlibabaBulkImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;
    public int $tries = 1;

    public function __construct(public string $batchId)
    {
    }

    /** The batch file names the store that asked for the import. */
    public function middleware(): array
    {
        return [new RunInStoreDatabase((string) ($this->readBatch()['database'] ?? ''))];
    }

    public function handle(AlibabaImportService $importService): void
    {
        // The worker and the scheduler can both find the same batch.
        $lock = Cache::lock("alibaba_bulk_batch:{$this->batchId}", 960);
        if (!$lock->get()) {
            return;
        }

        try {
            $this->process($importService);
        } finally {
            $lock->release();
        }
    }

    private function process(AlibabaImportService $importService): void
    {
        $batchData = $this->readBatch();
        if (!in_array($batchData['status'] ?? '', ['pending', 'processing'], true)) {
            return;
        }

        // After a restart only the items that are not in the catalogue yet are imported.
        $open = array_keys(array_filter($batchData['items'] ?? [], fn ($i) => ($i['status'] ?? '') !== 'completed'));
        $batchData['status'] = 'processing';
        $batchData['started_at'] = $batchData['started_at'] ?? now()->toDateTimeString();
        unset($batchData['completed_at'], $batchData['error']);
        $this->saveBatch($batchData);

        try {
            $importService->bulkImportProducts(
                array_map(fn ($index) => $batchData['items'][$index]['product_id_or_url'], $open),
                isset($batchData['profit_margin_percent']) ? (float) $batchData['profit_margin_percent'] : null,
                isset($batchData['category_id']) ? (int) $batchData['category_id'] : null,
                isset($batchData['default_stock']) ? (int) $batchData['default_stock'] : null,
                $batchData['product_status'] ?? null,
                function ($current, $total, $itemResult) use (&$batchData, $open) {
                    $batchData['items'][$open[$current - 1]] = $itemResult;
                    $this->saveBatch($batchData);
                },
                (string) ($batchData['markup_type'] ?? 'percentage')
            );
            $batchData['status'] = 'completed';
            $batchData['completed_at'] = now()->toDateTimeString();
        } catch (Throwable $e) {
            $batchData['status'] = 'failed';
            $batchData['error'] = 'The import stopped because of a server error. Please try again.';
            Log::error("Alibaba batch {$this->batchId} failed: " . $e->getMessage());
        }
        $this->saveBatch($batchData);
    }

    private function path(): string
    {
        return "alibaba_imports/{$this->batchId}.json";
    }

    private function readBatch(): array
    {
        $disk = Storage::disk('local');
        $data = $disk->exists($this->path()) ? json_decode((string) $disk->get($this->path()), true) : null;

        return is_array($data) ? $data : [];
    }

    private function saveBatch(array &$batchData): void
    {
        $statuses = array_count_values(array_map(fn ($i) => (string) ($i['status'] ?? ''), $batchData['items'] ?? []));
        $batchData['successful_count'] = $statuses['completed'] ?? 0;
        $batchData['failed_count'] = $statuses['failed'] ?? 0;
        $batchData['processed_count'] = $batchData['successful_count'] + $batchData['failed_count'];
        Storage::disk('local')->put($this->path(), json_encode($batchData, JSON_PRETTY_PRINT));
    }
}
