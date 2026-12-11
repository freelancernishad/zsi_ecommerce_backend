<?php

namespace Alibaba\Jobs;

use Alibaba\Services\AlibabaImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessAlibabaBulkImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    public function __construct(public string $batchId)
    {
    }

    public function handle(AlibabaImportService $importService): void
    {
        $filePath = "alibaba_imports/{$this->batchId}.json";
        if (!Storage::disk('local')->exists($filePath)) {
            return;
        }

        $batchData = json_decode((string) Storage::disk('local')->get($filePath), true) ?: [];
        $items = array_column($batchData['items'] ?? [], 'product_id_or_url');
        $batchData['status'] = 'processing';
        $batchData['started_at'] = now()->toDateTimeString();
        Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));

        try {
            $importService->bulkImportProducts(
                $items,
                isset($batchData['profit_margin_percent']) ? (float) $batchData['profit_margin_percent'] : null,
                isset($batchData['category_id']) ? (int) $batchData['category_id'] : null,
                isset($batchData['default_stock']) ? (int) $batchData['default_stock'] : null,
                $batchData['product_status'] ?? null,
                function ($current, $total, $itemResult) use ($filePath, &$batchData) {
                    $batchData['items'][$current - 1] = $itemResult;
                    $batchData['processed_count'] = $current;
                    $batchData['successful_count'] = count(array_filter($batchData['items'], fn ($i) => ($i['status'] ?? '') === 'completed'));
                    $batchData['failed_count'] = count(array_filter($batchData['items'], fn ($i) => ($i['status'] ?? '') === 'failed'));
                    if ($current >= $total) {
                        $batchData['status'] = 'completed';
                        $batchData['completed_at'] = now()->toDateTimeString();
                    }
                    Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));
                },
                (string) ($batchData['markup_type'] ?? 'percentage')
            );
        } catch (Throwable $e) {
            $batchData['status'] = 'failed';
            $batchData['error'] = $e->getMessage();
            Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));
        }
    }
}
