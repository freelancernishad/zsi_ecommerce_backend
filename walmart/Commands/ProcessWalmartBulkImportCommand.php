<?php

namespace Walmart\Commands;

use App\Services\TenantDatabaseManager;
use App\Services\TenantSettingsLoader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use Walmart\Services\WalmartImportService;

class ProcessWalmartBulkImportCommand extends Command
{
    protected $signature = 'walmart:process-bulk-import {batchId : The ID of the Walmart bulk import batch file}';

    protected $description = 'Process a Walmart bulk import batch in an asynchronous background CLI process';

    public function handle(WalmartImportService $importService): int
    {
        @set_time_limit(0);

        $batchId = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $this->argument('batchId'));
        $filePath = "walmart_imports/{$batchId}.json";

        if (!Storage::disk('local')->exists($filePath)) {
            $this->error("Batch file {$filePath} not found.");
            return Command::FAILURE;
        }

        $batchData = json_decode((string) Storage::disk('local')->get($filePath), true);
        if (!is_array($batchData) || empty($batchData['items_input'])) {
            $this->error("Invalid batch data in {$filePath}.");
            return Command::FAILURE;
        }

        $originalDb = Config::get('database.connections.mysql.database');
        $targetDb = !empty($batchData['database']) ? (string) $batchData['database'] : null;

        if ($targetDb && $targetDb !== $originalDb) {
            if (!TenantDatabaseManager::switchByDomainOrDatabase(null, $targetDb)) {
                Config::set('database.connections.mysql.database', $targetDb);
                if (Config::get('database.default') === 'mysql') {
                    DB::purge('mysql');
                    DB::reconnect('mysql');
                }
            }
            if (Config::get('database.default') === 'mysql') {
                TenantSettingsLoader::applyForCurrentTenant();
            }
        }

        $dbLockKey = 'walmart_bulk_batch:' . ($targetDb ?: $originalDb ?: 'default') . ':' . $batchId;
        $lock = Cache::lock($dbLockKey, 600);
        if (!$lock->get()) {
            $this->warn("Batch {$batchId} is already being processed by another worker.");
            return Command::SUCCESS;
        }

        try {
            $itemsInput = array_values(array_map('strval', $batchData['items_input']));
            $options = [
                'identifier_type' => $batchData['identifier_type'] ?? 'auto',
                'markup_type' => $batchData['markup_type'] ?? 'percentage',
                'markup_value' => isset($batchData['markup_value']) ? (float) $batchData['markup_value'] : (float) ($batchData['profit_margin_percent'] ?? 20.0),
                'category_id' => !empty($batchData['category_id']) ? (int) $batchData['category_id'] : null,
                'default_stock' => !empty($batchData['default_stock']) ? (int) $batchData['default_stock'] : 20,
                'status' => (string) ($batchData['product_status'] ?? 'draft'),
                'allow_reimport' => true,
            ];

            if (empty($batchData['items']) || !is_array($batchData['items'])) {
                $batchData['items'] = array_map(fn (string $input) => [
                    'product_id_or_url' => $input,
                    'status' => 'pending',
                ], $itemsInput);
            }

            $batchData['status'] = 'processing';
            $batchData['started_at'] = $batchData['started_at'] ?? now()->toDateTimeString();
            unset($batchData['completed_at']);
            Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));

            $completedInputs = [];
            foreach ($batchData['items'] as $existingItem) {
                if (($existingItem['status'] ?? '') === 'completed' && !empty($existingItem['product_id_or_url'])) {
                    $completedInputs[(string) $existingItem['product_id_or_url']] = true;
                }
            }

            $remainingInputs = array_values(array_filter(
                $itemsInput,
                fn (string $input) => !isset($completedInputs[$input])
            ));

            if (!empty($remainingInputs)) {
                $importService->bulkImportProducts(
                    $remainingInputs,
                    $options,
                    function (int $current, int $total, array $itemResult) use ($filePath, &$batchData): void {
                        $itemInput = (string) ($itemResult['product_id_or_url'] ?? '');
                        $replaced = false;
                        foreach ($batchData['items'] as $idx => $existing) {
                            if ((string) ($existing['product_id_or_url'] ?? '') === $itemInput) {
                                $batchData['items'][$idx] = $itemResult;
                                $replaced = true;
                                break;
                            }
                        }
                        if (!$replaced) {
                            $batchData['items'][] = $itemResult;
                        }

                        $this->recomputeBatchCounters($batchData);
                        Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));
                    }
                );
            }

            $this->recomputeBatchCounters($batchData);
            $batchData['completed_at'] = now()->toDateTimeString();
            if ($batchData['failed_count'] === 0) {
                $batchData['status'] = 'completed';
            } elseif ($batchData['successful_count'] > 0) {
                $batchData['status'] = 'partially_completed';
            } else {
                $batchData['status'] = 'failed';
            }

            Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));
            $this->info("Completed Walmart bulk import batch {$batchId} ({$batchData['status']}).");

            return Command::SUCCESS;
        } catch (Throwable $e) {
            Log::error("Walmart bulk import batch {$batchId} failed: " . $e->getMessage());
            $batchData['status'] = 'failed';
            $batchData['error'] = $e->getMessage();
            Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));
            $this->error("Failed Walmart bulk import batch {$batchId}: " . $e->getMessage());
            return Command::FAILURE;
        } finally {
            optional($lock)->release();
            if ($targetDb && $targetDb !== $originalDb && Config::get('database.default') === 'mysql') {
                Config::set('database.connections.mysql.database', $originalDb);
                DB::purge('mysql');
                DB::reconnect('mysql');
            }
        }
    }

    protected function recomputeBatchCounters(array &$batchData): void
    {
        $items = is_array($batchData['items'] ?? null) ? $batchData['items'] : [];
        $successful = count(array_filter($items, fn ($i) => ($i['status'] ?? '') === 'completed'));
        $failed = count(array_filter($items, fn ($i) => ($i['status'] ?? '') === 'failed'));

        $batchData['total'] = count($batchData['items_input'] ?? $items);
        $batchData['total_items'] = $batchData['total'];
        $batchData['successful_count'] = $successful;
        $batchData['failed_count'] = $failed;
        $batchData['processed_count'] = $successful + $failed;
    }
}
