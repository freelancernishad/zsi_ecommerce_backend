<?php

namespace Amazon\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SiteSetting;
use App\Support\SyncClock;
use App\Support\SyncPriceRule;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AmazonDatasetImportService
{
    public const DEFAULT_DATASET_ID = 'gd_l7q7dkf244hwjntr0';
    public const DEFAULT_ZIPCODE = '11372';

    /**
     * Load Bright Data Dataset API configuration without exposing the raw API key.
     */
    public function getConfig(): array
    {
        $amazonSettings = SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
        $syncSettings = SiteSetting::where('group', 'amazon_sync')->pluck('value', 'key')->toArray();

        $apiKey = trim((string) ($amazonSettings['amazon_brightdata_api_key'] ?? config('amazon.brightdata_api_key', '')));
        $datasetId = trim((string) ($syncSettings['brightdata_dataset_id'] ?? self::DEFAULT_DATASET_ID));
        if ($datasetId === '') {
            $datasetId = self::DEFAULT_DATASET_ID;
        }

        return [
            'has_api_key' => $apiKey !== '',
            'dataset_id' => $datasetId,
            'default_zipcode' => self::DEFAULT_ZIPCODE,
        ];
    }

    /**
     * Resolve internal Amazon credentials and defaults.
     */
    protected function resolveCredentials(?string $overrideDatasetId = null): array
    {
        $amazonSettings = SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
        $syncSettings = SiteSetting::where('group', 'amazon_sync')->pluck('value', 'key')->toArray();

        $apiKey = trim((string) ($amazonSettings['amazon_brightdata_api_key'] ?? config('amazon.brightdata_api_key', '')));
        $datasetId = trim((string) ($overrideDatasetId ?: ($syncSettings['brightdata_dataset_id'] ?? self::DEFAULT_DATASET_ID)));
        if ($datasetId === '') {
            $datasetId = self::DEFAULT_DATASET_ID;
        }

        $defaultStock = !empty($amazonSettings['amazon_default_stock'])
            ? max(1, (int) $amazonSettings['amazon_default_stock'])
            : 20;

        $defaultStatus = !empty($amazonSettings['amazon_default_status'])
            ? (string) $amazonSettings['amazon_default_status']
            : 'published';

        $affiliateTag = trim((string) ($amazonSettings['amazon_affiliate_tag'] ?? ''));

        return [
            'api_key' => $apiKey,
            'dataset_id' => $datasetId,
            'default_stock' => $defaultStock,
            'default_status' => in_array($defaultStatus, ['published', 'draft'], true) ? $defaultStatus : 'published',
            'affiliate_tag' => $affiliateTag,
        ];
    }

    /**
     * Sanitize US ZIP code (digits only, 5 chars, fallback 11372).
     */
    public function sanitizeZipcode(?string $zipcode): string
    {
        $digits = preg_replace('/[^\d]/', '', (string) $zipcode);
        if (strlen($digits) >= 5) {
            return substr($digits, 0, 5);
        }
        return self::DEFAULT_ZIPCODE;
    }

    /**
     * Resolve short share links (a.co, amzn.to, amzn.eu, amzn.asia).
     */
    protected function resolveShortUrl(string $input): string
    {
        $trimmed = trim($input);
        if (!preg_match('/^https?:\/\/(?:www\.)?(a\.co|amzn\.to|amzn\.eu|amzn\.asia)\//i', $trimmed)) {
            return $trimmed;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
                'Accept-Language' => 'en-US,en;q=0.9',
            ])->withOptions(['allow_redirects' => AmazonMarketplace::shareLinkRedirects()])->timeout(12)->get($trimmed);

            $effective = (string) ($response->effectiveUri() ?: '');
            if (AmazonMarketplace::hostFromUrl($effective) !== null) {
                return $effective;
            }
        } catch (Exception $e) {
            Log::warning("AmazonDatasetImportService failed resolving short URL {$trimmed}: " . $e->getMessage());
        }

        return $trimmed;
    }

    /**
     * Extract 10-char ASIN/ISBN from an Amazon URL or raw ASIN string.
     */
    public function extractAsin(string $input): string
    {
        $input = trim($input);

        if (preg_match('/(?:\/dp\/|\/gp\/product\/|\/gp\/aw\/d\/|\/o\/ASIN\/|\/product\/)([A-Z0-9]{10})(?:[\/?&#]|$)/i', $input, $matches)) {
            return strtoupper($matches[1]);
        }

        if (preg_match('/(B0[0-9A-Z]{8})/i', $input, $matches)) {
            return strtoupper($matches[1]);
        }

        if (preg_match('/^[A-Z0-9]{10}$/i', $input)) {
            return strtoupper($input);
        }

        return '';
    }

    /**
     * Enrich a single child variant ASIN via Bright Data Dataset API for a target ZIP code.
     * Designed for fast progressive per-variant UI loading (one-by-one) without Cloudflare timeouts.
     */
    public function enrichSingleVariant(
        string $asinInput,
        string $zipcode = self::DEFAULT_ZIPCODE,
        ?string $datasetId = null,
        array $existingAttributes = []
    ): array {
        @set_time_limit(180);
        $creds = $this->resolveCredentials($datasetId);
        if ($creds['api_key'] === '') {
            throw new Exception('Bright Data API Key is not configured in Amazon Scraper Settings.', 422);
        }

        $asin = $this->extractAsin($asinInput);
        if ($asin === '') {
            throw new Exception("Invalid Amazon variant ASIN: {$asinInput}", 422);
        }

        $zip = $this->sanitizeZipcode($zipcode);
        $recordsByAsin = $this->fetchRecordsFromDataset([$asin], $zip, $creds['dataset_id'], $creds['api_key']);
        $rec = $recordsByAsin[$asin] ?? [
            'asin' => $asin,
            'url' => "https://www.amazon.com/dp/{$asin}",
            'error' => 'Bright Data Dataset API did not return a record for this variant ASIN.',
        ];

        $child = $this->normalizeRecord($rec, $asin, $zip, $creds['default_stock']);

        // Preserve existing nested attributes, backfilling from child's authoritative variant_attributes if needed
        $mergedAttributes = $existingAttributes;
        $childVariantAttrs = $this->extractCurrentVariantAttributes($rec);
        if (!empty($childVariantAttrs)) {
            if (empty($mergedAttributes)) {
                $mergedAttributes = $childVariantAttrs;
            } else {
                foreach ($childVariantAttrs as $ck => $cv) {
                    if (!isset($mergedAttributes[$ck]) && $cv !== '') {
                        $mergedAttributes[$ck] = $cv;
                    }
                }
            }
        }

        return [
            'asin' => $asin,
            'price' => $child['price'],
            'product_title' => !empty($child['title']) ? trim((string) $child['title']) : null,
            'image' => $child['images'][0] ?? null,
            'available' => $child['deliverable_to_zip'],
            'stock' => $child['stock'],
            'deliverable_to_zip' => $child['deliverable_to_zip'],
            'delivery_status' => $child['delivery_status'],
            'lowest_other_seller_price' => $child['lowest_other_seller_price'] ?? null,
            'local_grocery_price' => $child['local_grocery_price'] ?? null,
            'delivery_reason' => $child['delivery_reason'] ?? '',
            'attributes' => !empty($mergedAttributes) ? $mergedAttributes : null,
            'title' => !empty($mergedAttributes) ? implode(' / ', array_values($mergedAttributes)) : null,
        ];
    }

    /**
     * Start an asynchronous Bright Data Dataset API preview job (returns immediately in ~1-2s,
     * preventing Cloudflare 524 origin timeouts on products with many variants).
     */
    public function startPreviewJob(
        array $asinsOrUrls,
        string $zipcode = self::DEFAULT_ZIPCODE,
        bool $enrichVariants = true,
        ?string $datasetId = null
    ): array {
        $creds = $this->resolveCredentials($datasetId);
        if ($creds['api_key'] === '') {
            throw new Exception('Bright Data API Key is not configured in Amazon Scraper Settings.', 422);
        }

        $zip = $this->sanitizeZipcode($zipcode);
        [$asinInputs, $invalidInputs] = $this->parseAsinInputs($asinsOrUrls);

        if (empty($asinInputs)) {
            $detail = !empty($invalidInputs) ? ' Invalid entries: ' . implode(', ', array_slice($invalidInputs, 0, 5)) : '';
            throw new Exception("No valid Amazon ASINs or URLs found.{$detail}", 422);
        }

        $targetAsins = array_slice(array_keys($asinInputs), 0, 25);
        $parentSnapshotId = $this->triggerDatasetSnapshot($targetAsins, $zip, $creds['dataset_id'], $creds['api_key']);

        $jobId = 'ds_' . Str::lower(Str::random(16)) . '_' . time();
        $jobState = [
            'job_id' => $jobId,
            'status' => 'processing',
            'stage' => 'fetching_parents',
            'zipcode' => $zip,
            'dataset_id' => $creds['dataset_id'],
            'default_stock' => $creds['default_stock'],
            'enrich_variants' => $enrichVariants,
            'target_asins' => $targetAsins,
            'invalid_inputs' => $invalidInputs,
            'parent_snapshot_id' => $parentSnapshotId,
            'items' => [],
            'child_snapshots' => [],
            'normalized_children' => [],
            'created_at' => time(),
            'updated_at' => time(),
            'message' => "Fetching " . count($targetAsins) . " Amazon product(s) for ZIP {$zip} via Bright Data Dataset API...",
        ];

        $this->savePreviewJob($jobId, $jobState);
        $this->cleanupStalePreviewJobs();

        return [
            'job_id' => $jobId,
            'status' => 'processing',
            'stage' => 'fetching_parents',
            'zipcode' => $zip,
            'dataset_id' => $creds['dataset_id'],
            'parent_count' => count($targetAsins),
            'variant_count' => 0,
            'message' => $jobState['message'],
        ];
    }

    /**
     * Poll & advance an asynchronous Bright Data Dataset API preview job.
     * Every call completes in ~0.5-3s so it never hits Cloudflare 524 timeouts.
     */
    public function pollPreviewJob(string $jobId): array
    {
        $job = $this->loadPreviewJob($jobId);
        if ($job === null) {
            throw new Exception('Dataset preview job not found or expired. Please try again.', 404);
        }

        if (($job['status'] ?? '') === 'completed' && isset($job['result'])) {
            return [
                'job_id' => $jobId,
                'status' => 'completed',
                'stage' => 'completed',
                'zipcode' => $job['zipcode'],
                'dataset_id' => $job['dataset_id'],
                'message' => 'Preview ready.',
                'result' => $job['result'],
            ];
        }

        if (($job['status'] ?? '') === 'failed') {
            return [
                'job_id' => $jobId,
                'status' => 'failed',
                'stage' => 'failed',
                'zipcode' => $job['zipcode'] ?? self::DEFAULT_ZIPCODE,
                'dataset_id' => $job['dataset_id'] ?? self::DEFAULT_DATASET_ID,
                'message' => $job['error'] ?? 'Dataset API preview failed.',
                'error' => $job['error'] ?? 'Dataset API preview failed.',
            ];
        }

        $creds = $this->resolveCredentials($job['dataset_id'] ?? null);
        if ($creds['api_key'] === '') {
            throw new Exception('Bright Data API Key is not configured in Amazon Scraper Settings.', 422);
        }

        // Guard against runaway jobs (> 6 minutes)
        if (time() - (int) ($job['created_at'] ?? time()) > 360) {
            $job['status'] = 'failed';
            $job['stage'] = 'failed';
            $job['error'] = 'Timed out waiting for Bright Data Dataset API snapshot.';
            $job['updated_at'] = time();
            $this->savePreviewJob($jobId, $job);

            return [
                'job_id' => $jobId,
                'status' => 'failed',
                'stage' => 'failed',
                'zipcode' => $job['zipcode'],
                'dataset_id' => $job['dataset_id'],
                'message' => $job['error'],
                'error' => $job['error'],
            ];
        }

        $zip = (string) ($job['zipcode'] ?? self::DEFAULT_ZIPCODE);
        $defaultStock = (int) ($job['default_stock'] ?? $creds['default_stock']);

        if (($job['stage'] ?? '') === 'fetching_parents') {
            $parentSnapshotId = (string) ($job['parent_snapshot_id'] ?? '');
            $state = $this->checkSnapshotProgress($parentSnapshotId, $creds['api_key']);

            if ($state === 'failed') {
                $job['status'] = 'failed';
                $job['stage'] = 'failed';
                $job['error'] = "Bright Data snapshot {$parentSnapshotId} failed.";
                $job['updated_at'] = time();
                $this->savePreviewJob($jobId, $job);

                return [
                    'job_id' => $jobId,
                    'status' => 'failed',
                    'stage' => 'failed',
                    'zipcode' => $zip,
                    'dataset_id' => $job['dataset_id'],
                    'message' => $job['error'],
                    'error' => $job['error'],
                ];
            }

            if ($state !== 'ready') {
                return [
                    'job_id' => $jobId,
                    'status' => 'processing',
                    'stage' => 'fetching_parents',
                    'zipcode' => $zip,
                    'dataset_id' => $job['dataset_id'],
                    'parent_count' => count($job['target_asins'] ?? []),
                    'variant_count' => 0,
                    'message' => "Step 1/2: Fetching " . count($job['target_asins'] ?? []) . " Amazon product(s) for ZIP {$zip}...",
                ];
            }

            // Parent snapshot is ready -> download & normalize
            $recordsByAsin = $this->downloadSnapshotRecords($parentSnapshotId, $creds['api_key']);
            $items = [];
            foreach ($job['target_asins'] ?? [] as $asin) {
                $rec = $recordsByAsin[$asin] ?? [
                    'asin' => $asin,
                    'url' => "https://www.amazon.com/dp/{$asin}",
                    'error' => 'Bright Data Dataset API did not return a record for this ASIN.',
                ];
                $items[] = $this->normalizeRecord($rec, $asin, $zip, $defaultStock);
            }

            $job['items'] = $items;

            // Collect child variant ASINs to enrich for ZIP deliverability & live pricing
            $childAsins = [];
            if (!empty($job['enrich_variants']) && !empty($items)) {
                $parentAsinSet = [];
                foreach ($items as $it) {
                    $parentAsinSet[$it['asin']] = true;
                }
                foreach ($items as $it) {
                    foreach ($it['variants'] ?? [] as $v) {
                        $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                        if (strlen($vAsin) === 10 && !isset($parentAsinSet[$vAsin]) && !isset($childAsins[$vAsin])) {
                            $childAsins[$vAsin] = true;
                        }
                    }
                }
            }

            if (!empty($childAsins)) {
                $childSnapshots = [];
                foreach (array_chunk(array_keys($childAsins), 50) as $chunk) {
                    try {
                        $cSnapId = $this->triggerDatasetSnapshot($chunk, $zip, $job['dataset_id'], $creds['api_key']);
                        $childSnapshots[] = [
                            'snapshot_id' => $cSnapId,
                            'asins' => $chunk,
                            'status' => 'running',
                        ];
                    } catch (Exception $e) {
                        Log::warning("AmazonDatasetImportService async child snapshot trigger failed: " . $e->getMessage());
                    }
                }

                if (!empty($childSnapshots)) {
                    $job['stage'] = 'enriching_variants';
                    $job['child_snapshots'] = $childSnapshots;
                    $job['variant_count'] = count($childAsins);
                    $job['updated_at'] = time();
                    $job['message'] = "Step 2/2: Checking ZIP {$zip} delivery & prices for " . count($childAsins) . " variant(s)...";
                    $this->savePreviewJob($jobId, $job);

                    return [
                        'job_id' => $jobId,
                        'status' => 'processing',
                        'stage' => 'enriching_variants',
                        'zipcode' => $zip,
                        'dataset_id' => $job['dataset_id'],
                        'parent_count' => count($job['target_asins'] ?? []),
                        'variant_count' => count($childAsins),
                        'message' => $job['message'],
                    ];
                }
            }

            // No child variants to enrich -> finalize immediately
            $result = $this->finalizePreviewResult($items, $job['invalid_inputs'] ?? [], $zip, $job['dataset_id']);
            $job['status'] = 'completed';
            $job['stage'] = 'completed';
            $job['result'] = $result;
            $job['updated_at'] = time();
            $this->savePreviewJob($jobId, $job);

            return [
                'job_id' => $jobId,
                'status' => 'completed',
                'stage' => 'completed',
                'zipcode' => $zip,
                'dataset_id' => $job['dataset_id'],
                'message' => "Checked {$result['summary']['total']} Amazon product(s) for ZIP {$zip} via Bright Data Dataset API.",
                'result' => $result,
            ];
        }

        if (($job['stage'] ?? '') === 'enriching_variants') {
            $childSnapshots = $job['child_snapshots'] ?? [];
            $normalizedChildren = $job['normalized_children'] ?? [];
            $anyPending = false;
            $readyCount = 0;

            foreach ($childSnapshots as &$snap) {
                $sStatus = $snap['status'] ?? 'running';
                if ($sStatus === 'done' || $sStatus === 'failed') {
                    $readyCount++;
                    continue;
                }

                $state = $this->checkSnapshotProgress((string) $snap['snapshot_id'], $creds['api_key']);
                if ($state === 'ready') {
                    try {
                        $cRecords = $this->downloadSnapshotRecords((string) $snap['snapshot_id'], $creds['api_key']);
                        foreach ($cRecords as $cAsin => $cRec) {
                            $normalizedChildren[$cAsin] = $this->normalizeRecord($cRec, $cAsin, $zip, $defaultStock);
                        }
                        $snap['status'] = 'done';
                    } catch (Exception $e) {
                        Log::warning("AmazonDatasetImportService async child snapshot download failed: " . $e->getMessage());
                        $snap['status'] = 'failed';
                    }
                    $readyCount++;
                } elseif ($state === 'failed') {
                    $snap['status'] = 'failed';
                    $readyCount++;
                } else {
                    $anyPending = true;
                }
            }
            unset($snap);

            $job['child_snapshots'] = $childSnapshots;
            $job['normalized_children'] = $normalizedChildren;
            $job['updated_at'] = time();

            if ($anyPending) {
                $this->savePreviewJob($jobId, $job);
                return [
                    'job_id' => $jobId,
                    'status' => 'processing',
                    'stage' => 'enriching_variants',
                    'zipcode' => $zip,
                    'dataset_id' => $job['dataset_id'],
                    'parent_count' => count($job['target_asins'] ?? []),
                    'variant_count' => (int) ($job['variant_count'] ?? 0),
                    'chunks_ready' => $readyCount,
                    'chunks_total' => count($childSnapshots),
                    'message' => "Step 2/2: Checking ZIP {$zip} delivery & prices for " . (int) ($job['variant_count'] ?? 0) . " variant(s)...",
                ];
            }

            // All child snapshots finished -> merge into parent items & finalize
            $items = $this->mergeEnrichedChildrenIntoItems($job['items'] ?? [], $normalizedChildren);
            $result = $this->finalizePreviewResult($items, $job['invalid_inputs'] ?? [], $zip, $job['dataset_id']);

            $job['status'] = 'completed';
            $job['stage'] = 'completed';
            $job['result'] = $result;
            $job['normalized_children'] = []; // Free disk space once merged
            $job['items'] = [];
            $this->savePreviewJob($jobId, $job);

            return [
                'job_id' => $jobId,
                'status' => 'completed',
                'stage' => 'completed',
                'zipcode' => $zip,
                'dataset_id' => $job['dataset_id'],
                'message' => "Checked {$result['summary']['total']} Amazon product(s) for ZIP {$zip} via Bright Data Dataset API.",
                'result' => $result,
            ];
        }

        throw new Exception('Invalid Dataset preview job state.', 500);
    }

    /**
     * Parse raw ASINs/URLs into deduplicated ASIN map + invalid entries list.
     *
     * @return array{0: array<string, string>, 1: array<int, string>}
     */
    protected function parseAsinInputs(array $asinsOrUrls): array
    {
        $asinInputs = [];
        $invalidInputs = [];

        foreach ($asinsOrUrls as $raw) {
            $rawStr = trim((string) $raw);
            if ($rawStr === '') {
                continue;
            }
            $resolved = $this->resolveShortUrl($rawStr);
            $asin = $this->extractAsin($resolved);
            if ($asin === '') {
                $invalidInputs[] = $rawStr;
                continue;
            }
            if (!isset($asinInputs[$asin])) {
                $asinInputs[$asin] = $resolved;
            }
        }

        return [$asinInputs, $invalidInputs];
    }

    /**
     * Append invalid input placeholders and compute summary counts for a preview payload.
     */
    protected function finalizePreviewResult(array $items, array $invalidInputs, string $zip, string $datasetId): array
    {
        foreach ($invalidInputs as $bad) {
            $items[] = [
                'asin' => $bad,
                'parent_asin' => null,
                'url' => $bad,
                'title' => "Invalid ASIN / URL: {$bad}",
                'brand' => '',
                'price' => 0.0,
                'list_price' => 0.0,
                'currency' => 'USD',
                'buybox_seller' => null,
                'other_sellers_count' => 0,
                'lowest_other_seller_price' => null,
                'local_grocery_price' => null,
                'availability' => '',
                'is_available' => false,
                'stock' => 0,
                'available' => false,
                'zipcode' => $zip,
                'delivery_status' => 'error',
                'deliverable_to_zip' => false,
                'delivery_reason' => 'Could not extract a valid 10-character Amazon ASIN from this input.',
                'delivery_messages' => [],
                'images' => [],
                'description' => '',
                'features' => [],
                'specifications' => [],
                'weight' => null,
                'weight_unit' => 'kg',
                'width' => null,
                'width_unit' => 'in',
                'height' => null,
                'height_unit' => 'in',
                'rating' => 0.0,
                'review_count' => 0,
                'sku' => "AMZ-{$bad}",
                'variants' => [],
                'raw_record' => ['input' => $bad, 'error' => 'Invalid ASIN/URL'],
            ];
        }

        $summary = [
            'total' => count($items),
            'deliverable' => 0,
            'undeliverable' => 0,
            'local_grocery_only' => 0,
            'no_featured_offer' => 0,
            'out_of_stock' => 0,
            'errors' => 0,
        ];

        foreach ($items as $item) {
            match ($item['delivery_status'] ?? 'error') {
                'deliverable' => $summary['deliverable']++,
                'undeliverable' => $summary['undeliverable']++,
                'local_grocery_only' => $summary['local_grocery_only']++,
                'no_featured_offer' => $summary['no_featured_offer']++,
                'out_of_stock' => $summary['out_of_stock']++,
                default => $summary['errors']++,
            };
        }

        return [
            'zipcode' => $zip,
            'dataset_id' => $datasetId,
            'summary' => $summary,
            'items' => $items,
        ];
    }

    /**
     * Trigger a Bright Data Dataset API async snapshot immediately (~1s response).
     */
    protected function triggerDatasetSnapshot(array $asins, string $zipcode, string $datasetId, string $apiKey): string
    {
        $payload = array_map(fn($asin) => [
            'url' => "https://www.amazon.com/dp/{$asin}",
            'zipcode' => $zipcode,
        ], array_values($asins));

        $endpoint = "https://api.brightdata.com/datasets/v3/trigger?dataset_id=" . urlencode($datasetId) . "&include_errors=true";

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(30)->post($endpoint, $payload);

        if (!$response->successful()) {
            $status = $response->status();
            throw new Exception(
                "Bright Data Dataset API HTTP {$status}: " . substr($response->body(), 0, 300),
                $status >= 400 ? $status : 502
            );
        }

        $bodyJson = $response->json();
        $snapshotId = trim((string) ($bodyJson['snapshot_id'] ?? ''));
        if ($snapshotId === '') {
            throw new Exception('Bright Data Dataset API trigger did not return a snapshot_id.', 502);
        }

        return $snapshotId;
    }

    /**
     * Check Bright Data snapshot status in a single fast request ('running' | 'ready' | 'failed').
     */
    protected function checkSnapshotProgress(string $snapshotId, string $apiKey): string
    {
        $progressUrl = "https://api.brightdata.com/datasets/v3/progress/" . urlencode($snapshotId);

        $progRes = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
        ])->timeout(20)->get($progressUrl);

        if (!$progRes->successful()) {
            return 'running';
        }

        $progData = $progRes->json();
        $state = strtolower((string) ($progData['status'] ?? ''));

        if ($state === 'ready') {
            return 'ready';
        }

        if (in_array($state, ['failed', 'cancelled', 'error'], true)) {
            return 'failed';
        }

        return 'running';
    }

    /**
     * Download a ready Bright Data snapshot and index records by ASIN.
     */
    protected function downloadSnapshotRecords(string $snapshotId, string $apiKey): array
    {
        $snapshotUrl = "https://api.brightdata.com/datasets/v3/snapshot/" . urlencode($snapshotId) . "?format=json";

        $dataRes = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
        ])->timeout(60)->get($snapshotUrl);

        if (!$dataRes->successful()) {
            throw new Exception(
                "Failed downloading Bright Data snapshot {$snapshotId} (HTTP {$dataRes->status()}).",
                502
            );
        }

        $records = $this->decodeBrightDataBody($dataRes->body());
        return $this->indexRecordsByAsin($records);
    }

    /**
     * Index raw Bright Data records by uppercase ASIN.
     */
    protected function indexRecordsByAsin(array $records): array
    {
        $byAsin = [];
        foreach ($records as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            $recAsin = strtoupper(trim((string) ($rec['asin'] ?? '')));
            if ($recAsin === '' && !empty($rec['input']['url'])) {
                $recAsin = $this->extractAsin((string) $rec['input']['url']);
            }
            if ($recAsin === '' && !empty($rec['url'])) {
                $recAsin = $this->extractAsin((string) $rec['url']);
            }
            if ($recAsin !== '') {
                $byAsin[$recAsin] = $rec;
            }
        }
        return $byAsin;
    }

    protected function previewJobPath(string $jobId): string
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
        return "amazon_dataset_jobs/{$safeId}.json";
    }

    protected function savePreviewJob(string $jobId, array $data): void
    {
        Storage::disk('local')->put($this->previewJobPath($jobId), json_encode($data));
    }

    protected function loadPreviewJob(string $jobId): ?array
    {
        $path = $this->previewJobPath($jobId);
        if (!Storage::disk('local')->exists($path)) {
            return null;
        }
        $decoded = json_decode((string) Storage::disk('local')->get($path), true);
        return is_array($decoded) ? $decoded : null;
    }

    protected function cleanupStalePreviewJobs(): void
    {
        try {
            $cutoff = time() - 7200; // 2 hours
            foreach (Storage::disk('local')->files('amazon_dataset_jobs') as $file) {
                if (Storage::disk('local')->lastModified($file) < $cutoff) {
                    Storage::disk('local')->delete($file);
                }
            }
        } catch (Throwable $e) {
            // Non-critical housekeeping
        }
    }

    /**
     * Preview Amazon products via Bright Data Dataset API with ZIP deliverability checks.
     */
    public function previewProducts(
        array $asinsOrUrls,
        string $zipcode = self::DEFAULT_ZIPCODE,
        bool $enrichVariants = true,
        ?string $datasetId = null
    ): array {
        @set_time_limit(600);
        $creds = $this->resolveCredentials($datasetId);
        if ($creds['api_key'] === '') {
            throw new Exception('Bright Data API Key is not configured in Amazon Scraper Settings.', 422);
        }

        $zip = $this->sanitizeZipcode($zipcode);

        $asinInputs = [];
        $invalidInputs = [];

        foreach ($asinsOrUrls as $raw) {
            $rawStr = trim((string) $raw);
            if ($rawStr === '') {
                continue;
            }
            $resolved = $this->resolveShortUrl($rawStr);
            $asin = $this->extractAsin($resolved);
            if ($asin === '') {
                $invalidInputs[] = $rawStr;
                continue;
            }
            if (!isset($asinInputs[$asin])) {
                $asinInputs[$asin] = $resolved;
            }
        }

        if (empty($asinInputs)) {
            $detail = !empty($invalidInputs) ? ' Invalid entries: ' . implode(', ', array_slice($invalidInputs, 0, 5)) : '';
            throw new Exception("No valid Amazon ASINs or URLs found.{$detail}", 422);
        }

        // Cap at 25 ASINs per preview request
        $targetAsins = array_slice(array_keys($asinInputs), 0, 25);

        $recordsByAsin = $this->fetchRecordsFromDataset($targetAsins, $zip, $creds['dataset_id'], $creds['api_key']);

        $items = [];
        foreach ($targetAsins as $asin) {
            $rec = $recordsByAsin[$asin] ?? [
                'asin' => $asin,
                'url' => "https://www.amazon.com/dp/{$asin}",
                'error' => 'Bright Data Dataset API did not return a record for this ASIN.',
            ];
            $items[] = $this->normalizeRecord($rec, $asin, $zip, $creds['default_stock']);
        }

        if ($enrichVariants && !empty($items)) {
            $items = $this->enrichChildVariants($items, $zip, $creds['dataset_id'], $creds['api_key'], $creds['default_stock']);
        }

        // Add any invalid input entries as error items so the user sees feedback
        foreach ($invalidInputs as $bad) {
            $items[] = [
                'asin' => $bad,
                'parent_asin' => null,
                'url' => $bad,
                'title' => "Invalid ASIN / URL: {$bad}",
                'brand' => '',
                'price' => 0.0,
                'list_price' => 0.0,
                'currency' => 'USD',
                'buybox_seller' => null,
                'other_sellers_count' => 0,
                'lowest_other_seller_price' => null,
                'local_grocery_price' => null,
                'availability' => '',
                'is_available' => false,
                'stock' => 0,
                'available' => false,
                'zipcode' => $zip,
                'delivery_status' => 'error',
                'deliverable_to_zip' => false,
                'delivery_reason' => 'Could not extract a valid 10-character Amazon ASIN from this input.',
                'delivery_messages' => [],
                'images' => [],
                'description' => '',
                'features' => [],
                'specifications' => [],
                'weight' => null,
                'weight_unit' => 'kg',
                'width' => null,
                'width_unit' => 'in',
                'height' => null,
                'height_unit' => 'in',
                'rating' => 0.0,
                'review_count' => 0,
                'sku' => "AMZ-{$bad}",
                'variants' => [],
                'raw_record' => ['input' => $bad, 'error' => 'Invalid ASIN/URL'],
            ];
        }

        $summary = [
            'total' => count($items),
            'deliverable' => 0,
            'undeliverable' => 0,
            'local_grocery_only' => 0,
            'no_featured_offer' => 0,
            'out_of_stock' => 0,
            'errors' => 0,
        ];

        foreach ($items as $item) {
            match ($item['delivery_status'] ?? 'error') {
                'deliverable' => $summary['deliverable']++,
                'undeliverable' => $summary['undeliverable']++,
                'local_grocery_only' => $summary['local_grocery_only']++,
                'no_featured_offer' => $summary['no_featured_offer']++,
                'out_of_stock' => $summary['out_of_stock']++,
                default => $summary['errors']++,
            };
        }

        return [
            'zipcode' => $zip,
            'dataset_id' => $creds['dataset_id'],
            'summary' => $summary,
            'items' => $items,
        ];
    }

    /**
     * Fetch records from Bright Data Web Scraper / Amazon Products Dataset API.
     * Supports immediate HTTP 200 (JSON / NDJSON) and async HTTP 202 snapshot polling.
     */
    protected function fetchRecordsFromDataset(array $asins, string $zipcode, string $datasetId, string $apiKey): array
    {
        $payload = array_map(fn($asin) => [
            'url' => "https://www.amazon.com/dp/{$asin}",
            'zipcode' => $zipcode,
        ], array_values($asins));

        $endpoint = "https://api.brightdata.com/datasets/v3/scrape?dataset_id=" . urlencode($datasetId) . "&format=json";

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(90)->post($endpoint, $payload);

        $status = $response->status();
        $records = [];

        if ($status === 202) {
            $bodyJson = $response->json();
            $snapshotId = trim((string) ($bodyJson['snapshot_id'] ?? ''));
            if ($snapshotId === '') {
                throw new Exception('Bright Data Dataset API returned HTTP 202 without a snapshot_id.', 502);
            }
            $records = $this->pollSnapshot($snapshotId, $apiKey);
        } elseif ($response->successful()) {
            $records = $this->decodeBrightDataBody($response->body());
        } else {
            throw new Exception(
                "Bright Data Dataset API HTTP {$status}: " . substr($response->body(), 0, 300),
                $status >= 400 ? $status : 502
            );
        }

        $byAsin = [];
        foreach ($records as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            $recAsin = strtoupper(trim((string) ($rec['asin'] ?? '')));
            if ($recAsin === '' && !empty($rec['input']['url'])) {
                $recAsin = $this->extractAsin((string) $rec['input']['url']);
            }
            if ($recAsin === '' && !empty($rec['url'])) {
                $recAsin = $this->extractAsin((string) $rec['url']);
            }
            if ($recAsin !== '') {
                $byAsin[$recAsin] = $rec;
            }
        }

        return $byAsin;
    }

    /**
     * Poll Bright Data async snapshot until ready (up to ~180s) and fetch JSON records.
     */
    protected function pollSnapshot(string $snapshotId, string $apiKey): array
    {
        $progressUrl = "https://api.brightdata.com/datasets/v3/progress/" . urlencode($snapshotId);
        $snapshotUrl = "https://api.brightdata.com/datasets/v3/snapshot/" . urlencode($snapshotId) . "?format=json";

        $maxAttempts = 42; // 42 * 2s = 84s (safely under Cloudflare 100s timeout)
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            sleep(2);

            $progRes = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
            ])->timeout(20)->get($progressUrl);

            if (!$progRes->successful()) {
                continue;
            }

            $progData = $progRes->json();
            $state = strtolower((string) ($progData['status'] ?? ''));

            if ($state === 'ready') {
                $dataRes = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                ])->timeout(60)->get($snapshotUrl);

                if (!$dataRes->successful()) {
                    throw new Exception(
                        "Failed downloading Bright Data snapshot {$snapshotId} (HTTP {$dataRes->status()}).",
                        502
                    );
                }

                return $this->decodeBrightDataBody($dataRes->body());
            }

            if (in_array($state, ['failed', 'cancelled', 'error'], true)) {
                throw new Exception("Bright Data snapshot {$snapshotId} ended with status: {$state}.", 502);
            }
        }

        throw new Exception("Timed out waiting for Bright Data snapshot {$snapshotId} to finish.", 504);
    }

    /**
     * Decode either a JSON array/object or NDJSON (newline-delimited JSON) body.
     */
    protected function decodeBrightDataBody(string $body): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            if (array_is_list($decoded)) {
                return $decoded;
            }
            if (isset($decoded['data']) && is_array($decoded['data'])) {
                return $decoded['data'];
            }
            return [$decoded];
        }

        // NDJSON fallback
        $lines = preg_split('/\r\n|\r|\n/', $trimmed);
        $records = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($row)) {
                $records[] = $row;
            }
        }

        return $records;
    }

    /**
     * Normalize a single Bright Data Dataset record and compute ZIP delivery diagnostics.
     */
    protected function normalizeRecord(array $rec, string $requestedAsin, string $zipcode, int $defaultStock): array
    {
        $asin = strtoupper(trim((string) ($rec['asin'] ?? $requestedAsin))) ?: $requestedAsin;
        $parentAsin = strtoupper(trim((string) ($rec['parent_asin'] ?? ''))) ?: null;
        $title = trim((string) ($rec['title'] ?? $rec['product_name'] ?? ''));
        $brand = trim((string) ($rec['brand'] ?? ''));
        $url = trim((string) ($rec['url'] ?? "https://www.amazon.com/dp/{$asin}"));
        $currency = AmazonMarketplace::currencyCode($rec['currency'] ?? null) ?? AmazonMarketplace::currencyForUrl($url) ?? 'USD';

        // Delivery messages (can be array of strings or single string)
        $deliveryMessages = [];
        if (!empty($rec['delivery'])) {
            if (is_array($rec['delivery'])) {
                foreach ($rec['delivery'] as $dLine) {
                    $clean = trim(strip_tags((string) $dLine));
                    if ($clean !== '') {
                        $deliveryMessages[] = $clean;
                    }
                }
            } elseif (is_string($rec['delivery'])) {
                $clean = trim(strip_tags($rec['delivery']));
                if ($clean !== '') {
                    $deliveryMessages[] = $clean;
                }
            }
        }

        $availability = trim((string) ($rec['availability'] ?? ''));
        $warning = trim((string) ($rec['warning'] ?? ''));
        $errorMsg = trim((string) ($rec['error'] ?? $rec['error_code'] ?? ''));
        $buyboxSeller = isset($rec['buybox_seller']) && is_string($rec['buybox_seller'])
            ? trim($rec['buybox_seller'])
            : (is_array($rec['buybox_seller'] ?? null) ? trim((string) ($rec['buybox_seller']['name'] ?? '')) : '');
        if ($buyboxSeller === '') {
            $buyboxSeller = null;
        }
        $sellerName = isset($rec['seller_name']) && is_string($rec['seller_name']) && trim($rec['seller_name']) !== ''
            ? trim($rec['seller_name'])
            : null;
        $shipsFrom = isset($rec['ships_from']) && is_string($rec['ships_from']) && trim($rec['ships_from']) !== ''
            ? trim($rec['ships_from'])
            : null;
        $buyingOptionType = strtoupper(trim((string) ($rec['buying_option_type'] ?? '')));
        $isHighPrice = !empty($rec['is_high_price']);
        $hasInactiveBuyBox = !empty($rec['inactive_buy_box']) || !empty($rec['all_inactive_buy_box']);

        // Other sellers (exclude local AmazonFresh / Whole Foods / ALM grocery offers)
        $otherSellersCount = 0;
        $lowestOtherSellerPrice = null;
        $localGroceryPrice = null;
        if (!empty($rec['other_sellers_prices']) && is_array($rec['other_sellers_prices'])) {
            foreach ($rec['other_sellers_prices'] as $offer) {
                if (is_array($offer)) {
                    $offerPrice = $this->parseNumericPrice($offer['price'] ?? $offer['final_price'] ?? $offer['seller_price'] ?? null);
                    if ($this->isLocalGroceryOffer($offer)) {
                        if ($offerPrice > 0 && ($localGroceryPrice === null || $offerPrice < $localGroceryPrice)) {
                            $localGroceryPrice = $offerPrice;
                        }
                        continue;
                    }
                } else {
                    $offerPrice = $this->parseNumericPrice($offer);
                }
                if ($offerPrice > 0) {
                    $otherSellersCount++;
                    if ($lowestOtherSellerPrice === null || $offerPrice < $lowestOtherSellerPrice) {
                        $lowestOtherSellerPrice = $offerPrice;
                    }
                }
            }
        }

        $price = $this->parseNumericPrice($rec['final_price'] ?? $rec['price'] ?? null);
        $initialPrice = $this->parseNumericPrice($rec['initial_price'] ?? null);
        $listPrice = ($initialPrice > $price && $price > 0) ? $initialPrice : 0.0;

        $deliveryLower = strtolower(implode(' ', $deliveryMessages));
        $availLower = strtolower($availability);
        $warningLower = strtolower($warning);
        $combinedDeliveryText = trim($deliveryLower . ' ' . $availLower . ' ' . $warningLower);

        $cannotShipToZip = (bool) preg_match(
            '/cannot be shipped to your selected delivery location|cannot be delivered to your selected delivery location|cannot be shipped to|not deliverable|doesn\'t ship to|does not ship to/i',
            $combinedDeliveryText
        );

        $explicitOutOfStock = (bool) preg_match(
            '/currently unavailable|out of stock|temporarily out of stock|we don\'t know when or if this item will be back/i',
            $availLower
        );
        $isAvailableFlag = array_key_exists('is_available', $rec) ? (bool) $rec['is_available'] : null;
        $outOfStock = $explicitOutOfStock || ($isAvailableFlag === false && !$cannotShipToZip);

        $isLocalGroceryOnly = $buyingOptionType === 'ALM'
            || (bool) preg_match('/amazon\s*fresh|whole\s*foods/i', trim(($buyboxSeller ?? '') . ' ' . ($sellerName ?? '') . ' ' . ($shipsFrom ?? '')))
            || ($buyboxSeller === null && $sellerName === null && (bool) preg_match('/2-hour delivery|free grocery delivery|amazon\s*fresh|whole\s*foods|orders over \$100/i', $deliveryLower))
            || ($buyboxSeller === null && $sellerName === null && $price > 0 && $localGroceryPrice !== null && abs($price - $localGroceryPrice) < 0.02);

        if ($isLocalGroceryOnly) {
            if ($localGroceryPrice === null && $price > 0) {
                $localGroceryPrice = $price;
            }
            $price = 0.0;
            $listPrice = 0.0;
        }

        $noFeaturedOfferText = str_contains($availLower, 'no featured offers')
            || str_contains($availLower, 'see all buying options')
            || str_contains($availLower, 'high price')
            || str_contains($deliveryLower, 'no featured offers');

        $noFeaturedOffer = $isHighPrice
            || $noFeaturedOfferText
            || ($buyboxSeller === null && $sellerName === null && $hasInactiveBuyBox)
            || ($price <= 0 && $buyboxSeller === null && !$outOfStock && !$cannotShipToZip && $errorMsg === '');

        if ($noFeaturedOffer && !$isLocalGroceryOnly && $buyboxSeller === null && $sellerName === null && $price > 0) {
            if ($lowestOtherSellerPrice === null || $price < $lowestOtherSellerPrice) {
                $lowestOtherSellerPrice = $price;
            }
            $price = 0.0;
            $listPrice = 0.0;
        }

        if ($errorMsg !== '' && $title === '') {
            $deliveryStatus = 'error';
        } elseif ($cannotShipToZip) {
            $deliveryStatus = 'undeliverable';
        } elseif ($outOfStock) {
            $deliveryStatus = 'out_of_stock';
        } elseif ($isLocalGroceryOnly) {
            $deliveryStatus = 'local_grocery_only';
        } elseif ($noFeaturedOffer) {
            $deliveryStatus = 'no_featured_offer';
        } elseif ($price > 0) {
            $deliveryStatus = 'deliverable';
        } else {
            $deliveryStatus = 'no_featured_offer';
        }

        $deliverableToZip = ($deliveryStatus === 'deliverable');

        // Build clear human-readable delivery reason
        $deliveryReason = match ($deliveryStatus) {
            'deliverable' => !empty($deliveryMessages)
                ? $deliveryMessages[0]
                : ($buyboxSeller ? "Ships to ZIP {$zipcode} (Sold by {$buyboxSeller})" : "Featured offer available for ZIP {$zipcode}"),
            'undeliverable' => !empty($deliveryMessages)
                ? implode(' | ', $deliveryMessages)
                : "This item cannot be shipped to ZIP {$zipcode}.",
            'out_of_stock' => $availability !== ''
                ? $availability
                : "Item is currently unavailable / out of stock for ZIP {$zipcode}.",
            'local_grocery_only' => sprintf(
                'AmazonFresh / Local Grocery only for ZIP %s (%s$100+ Prime grocery order required). %s',
                $zipcode,
                $localGroceryPrice ? '$' . number_format($localGroceryPrice, 2) . ', ' : '',
                $otherSellersCount > 0
                    ? "{$otherSellersCount} standard 3rd-party seller(s)" . ($lowestOtherSellerPrice ? ' from $' . number_format($lowestOtherSellerPrice, 2) : '') . '.'
                    : 'No standard shipping Buy Box offer.'
            ),
            'no_featured_offer' => ($isHighPrice ? 'Buy Box suppressed (High price). ' : '')
                . ($otherSellersCount > 0
                    ? "No featured Buy Box offer for ZIP {$zipcode} ({$otherSellersCount} 3rd-party seller(s)" . ($lowestOtherSellerPrice ? ' from $' . number_format($lowestOtherSellerPrice, 2) : '') . ').'
                    : "No featured Buy Box offer available for ZIP {$zipcode} (main Amazon offer may not ship here)."),
            default => $errorMsg !== '' ? $errorMsg : "Failed to fetch dataset record for {$asin}.",
        };

        // Stock estimate
        $stock = 0;
        if ($deliverableToZip) {
            if (preg_match('/only\s+(\d+)\s+left\s+in\s+stock/i', $availability, $sm)) {
                $stock = max(1, (int) $sm[1]);
            } else {
                $stock = $defaultStock;
            }
        }

        // Images (deduplicated)
        $images = [];
        $rawImages = [];
        if (!empty($rec['images']) && is_array($rec['images'])) {
            $rawImages = array_merge($rawImages, $rec['images']);
        }
        foreach (['image_url', 'image', 'main_image'] as $imgKey) {
            if (!empty($rec[$imgKey]) && is_string($rec[$imgKey])) {
                $rawImages[] = $rec[$imgKey];
            }
        }
        foreach ($rawImages as $img) {
            $imgUrl = trim((string) $img);
            if ($imgUrl !== '' && filter_var($imgUrl, FILTER_VALIDATE_URL)) {
                $images[$imgUrl] = true;
            }
        }
        $images = array_keys($images);

        // Features
        $features = [];
        if (!empty($rec['features']) && is_array($rec['features'])) {
            foreach ($rec['features'] as $f) {
                $clean = trim((string) $f);
                if ($clean !== '') {
                    $features[] = $clean;
                }
            }
        }

        // Specifications
        $specifications = [];
        foreach (['product_details', 'product_specifications', 'specifications'] as $specKey) {
            if (!empty($rec[$specKey]) && is_array($rec[$specKey])) {
                foreach ($rec[$specKey] as $k => $v) {
                    if (is_array($v) && isset($v['type'], $v['value'])) {
                        $sk = trim((string) $v['type']);
                        $sv = trim((string) $v['value']);
                        if ($sk !== '' && $sv !== '') {
                            $specifications[$sk] = $sv;
                        }
                    } elseif (is_string($k) && (is_string($v) || is_numeric($v))) {
                        $sk = trim($k);
                        $sv = trim((string) $v);
                        if ($sk !== '' && $sv !== '') {
                            $specifications[$sk] = $sv;
                        }
                    }
                }
            }
        }

        // Description HTML
        $descriptionParts = [];
        $rawDesc = trim((string) ($rec['description'] ?? ''));
        if ($rawDesc !== '') {
            $descriptionParts[] = '<p>' . nl2br(e($rawDesc)) . '</p>';
        }
        if (!empty($features)) {
            $lis = implode('', array_map(fn($f) => '<li>' . e($f) . '</li>', $features));
            $descriptionParts[] = "<ul>{$lis}</ul>";
        }
        if (!empty($specifications)) {
            $rows = '';
            foreach ($specifications as $sk => $sv) {
                $rows .= '<tr><th>' . e($sk) . '</th><td>' . e($sv) . '</td></tr>';
            }
            $descriptionParts[] = "<table><tbody>{$rows}</tbody></table>";
        }
        $descriptionHtml = implode("\n", $descriptionParts);

        // Physical weight & dimensions
        $dims = $this->extractPhysicalDimensions($rec, $specifications);

        // Variations from Dataset record (supports full multi-dimensional / nested variants like Link/Catalog import)
        $dimensionDefs = $this->extractDimensionDefinitions($rec);
        $currentVariantAttrs = $this->extractCurrentVariantAttributes($rec);
        $variants = [];
        if (!empty($rec['variations']) && is_array($rec['variations'])) {
            foreach ($rec['variations'] as $idx => $v) {
                if (!is_array($v)) {
                    continue;
                }
                $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                $isCurrent = ($vAsin !== '' && $vAsin === $asin);
                $rawName = trim((string) ($v['name'] ?? $v['title'] ?? ''));
                $vInput = $v;
                if ($isCurrent && !empty($currentVariantAttrs)) {
                    $vInput['attributes'] = array_merge($currentVariantAttrs, is_array($v['attributes'] ?? null) ? $v['attributes'] : []);
                }
                $vAttrs = $this->extractVariationAttributes($vInput, $dimensionDefs);

                if (empty($vAttrs) && $rawName !== '') {
                    $vAttrs['Option'] = $rawName;
                }

                $vTitle = !empty($vAttrs)
                    ? implode(' / ', array_values($vAttrs))
                    : ($rawName !== '' ? $rawName : 'Variant ' . ($idx + 1));

                $vPrice = $this->sanitizeVariationPrice(
                    $this->parseNumericPrice($v['price'] ?? $v['final_price'] ?? null),
                    $price
                );
                if ($vPrice <= 0 && $vAsin === $asin && $price > 0) {
                    $vPrice = $price;
                }

                $vImg = trim((string) ($v['image'] ?? $v['image_url'] ?? ''));
                if ($vImg === '' && !empty($images[0])) {
                    $vImg = $images[0];
                }

                $vAvailable = $isCurrent ? $deliverableToZip : false;
                $vDeliveryStatus = $isCurrent ? $deliveryStatus : 'unchecked';

                $variants[] = [
                    'id' => $vAsin ?: ('var_' . ($idx + 1)),
                    'asin' => $vAsin ?: $asin,
                    'title' => $vTitle,
                    'product_title' => ($isCurrent && $title !== '') ? $title : null,
                    'sku' => 'AMZ-' . ($vAsin ?: $asin),
                    'price' => $isCurrent ? $price : $vPrice,
                    'image' => $vImg ?: null,
                    'attributes' => $vAttrs,
                    'available' => $vAvailable,
                    'stock' => $isCurrent ? $stock : 0,
                    'deliverable_to_zip' => $vAvailable,
                    'delivery_status' => $vDeliveryStatus,
                    'lowest_other_seller_price' => $isCurrent ? $lowestOtherSellerPrice : null,
                    'local_grocery_price' => $isCurrent ? $localGroceryPrice : null,
                    'delivery_reason' => $isCurrent
                        ? $deliveryReason
                        : 'Pending ZIP deliverability verification.',
                ];
            }
        }

        if (empty($variants)) {
            $variants[] = [
                'id' => $asin,
                'asin' => $asin,
                'title' => $title !== '' ? 'Default Title' : $asin,
                'product_title' => $title !== '' ? $title : null,
                'sku' => "AMZ-{$asin}",
                'price' => $price,
                'image' => $images[0] ?? null,
                'attributes' => [],
                'available' => $deliverableToZip,
                'stock' => $stock,
                'deliverable_to_zip' => $deliverableToZip,
                'delivery_status' => $deliveryStatus,
                'lowest_other_seller_price' => $lowestOtherSellerPrice,
                'local_grocery_price' => $localGroceryPrice,
                'delivery_reason' => $deliveryReason,
            ];
        }

        $rating = min(5.0, max(0.0, round((float) ($rec['rating'] ?? 0.0), 2)));
        $reviewCount = max(0, (int) ($rec['reviews_count'] ?? $rec['review_count'] ?? 0));

        return [
            'pid' => $asin,
            'asin' => $asin,
            'parent_asin' => $parentAsin,
            'url' => $url,
            'title' => $title !== '' ? $title : "Amazon Product {$asin}",
            'brand' => $brand,
            'vendor' => $brand,
            'price' => $price,
            'cost_price' => $price,
            'list_price' => $listPrice,
            'currency' => $currency,
            'buybox_seller' => $buyboxSeller,
            'other_sellers_count' => $otherSellersCount,
            'lowest_other_seller_price' => $lowestOtherSellerPrice,
            'local_grocery_price' => $localGroceryPrice,
            'availability' => $availability,
            'is_available' => $isAvailableFlag,
            'stock' => $stock,
            'available' => $deliverableToZip,
            'zipcode' => $zipcode,
            'delivery_status' => $deliveryStatus,
            'deliverable_to_zip' => $deliverableToZip,
            'delivery_reason' => $deliveryReason,
            'delivery_messages' => $deliveryMessages,
            'images' => $images,
            'description' => $descriptionHtml,
            'features' => $features,
            'specifications' => $specifications,
            'weight' => $dims['weight'],
            'weight_unit' => $dims['weight_unit'],
            'width' => $dims['width'],
            'width_unit' => $dims['width_unit'],
            'height' => $dims['height'],
            'height_unit' => $dims['height_unit'],
            'is_physical' => true,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'sku' => "AMZ-{$asin}",
            'variant_options' => $this->buildVariantOptions(['variants' => $variants]),
            'variants' => $variants,
            'raw_record' => $rec,
        ];
    }

    /**
     * Enrich all unique child variant ASINs in chunks of 25 via Bright Data Dataset API for the same ZIP.
     */
    protected function enrichChildVariants(
        array $items,
        string $zipcode,
        string $datasetId,
        string $apiKey,
        int $defaultStock
    ): array {
        $childAsins = [];
        $parentAsinSet = [];

        foreach ($items as $item) {
            $parentAsinSet[$item['asin']] = true;
        }

        foreach ($items as $item) {
            foreach ($item['variants'] ?? [] as $v) {
                $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                if (strlen($vAsin) === 10 && !isset($parentAsinSet[$vAsin]) && !isset($childAsins[$vAsin])) {
                    $childAsins[$vAsin] = true;
                }
            }
        }

        $normalizedChildren = [];
        foreach ($items as $item) {
            if (!empty($item['asin'])) {
                $normalizedChildren[$item['asin']] = $item;
            }
        }

        if (!empty($childAsins)) {
            foreach (array_chunk(array_keys($childAsins), 50) as $chunk) {
                try {
                    $childRecords = $this->fetchRecordsFromDataset($chunk, $zipcode, $datasetId, $apiKey);
                    foreach ($childRecords as $cAsin => $cRec) {
                        $normalizedChildren[$cAsin] = $this->normalizeRecord($cRec, $cAsin, $zipcode, $defaultStock);
                    }
                } catch (Exception $e) {
                    Log::warning("AmazonDatasetImportService child variant chunk enrichment failed: " . $e->getMessage());
                }
            }
        }

        if (empty($normalizedChildren)) {
            return $items;
        }

        return $this->mergeEnrichedChildrenIntoItems($items, $normalizedChildren);
    }

    /**
     * Merge normalized child ASIN records into parent preview items' variants.
     */
    protected function mergeEnrichedChildrenIntoItems(array $items, array $normalizedChildren): array
    {
        foreach ($items as $item) {
            if (!empty($item['asin']) && !isset($normalizedChildren[$item['asin']])) {
                $normalizedChildren[$item['asin']] = $item;
            }
        }

        if (empty($normalizedChildren)) {
            return $items;
        }

        foreach ($items as &$item) {
            $parentDimDefs = $this->extractDimensionDefinitions(is_array($item['raw_record'] ?? null) ? $item['raw_record'] : []);
            foreach ($item['variants'] as &$v) {
                $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                if (isset($normalizedChildren[$vAsin])) {
                    $child = $normalizedChildren[$vAsin];
                    $v['price'] = $child['price'];
                    if (!empty($child['title'])) {
                        $v['product_title'] = trim((string) $child['title']);
                    }
                    if (!empty($child['images'][0])) {
                        $v['image'] = $child['images'][0];
                    }
                    // Backfill authoritative nested attributes from child's variant_attributes if needed
                    $childVariantAttrs = $this->extractCurrentVariantAttributes(
                        is_array($child['raw_record'] ?? null) ? $child['raw_record'] : []
                    );
                    if (!empty($childVariantAttrs) && (
                        empty($v['attributes']) ||
                        (!empty($parentDimDefs) && count($v['attributes']) < count($parentDimDefs))
                    )) {
                        $mergedAttrs = $this->extractVariationAttributes(
                            [
                                'name' => $v['title'] ?? '',
                                'attributes' => array_merge($childVariantAttrs, is_array($v['attributes'] ?? null) ? $v['attributes'] : []),
                            ],
                            $parentDimDefs
                        );
                        if (!empty($mergedAttrs)) {
                            $v['attributes'] = $mergedAttrs;
                            $v['title'] = implode(' / ', array_values($mergedAttrs));
                        }
                    }
                    $v['available'] = $child['deliverable_to_zip'];
                    $v['stock'] = $child['stock'];
                    $v['deliverable_to_zip'] = $child['deliverable_to_zip'];
                    $v['delivery_status'] = $child['delivery_status'];
                    $v['lowest_other_seller_price'] = $child['lowest_other_seller_price'] ?? null;
                    $v['local_grocery_price'] = $child['local_grocery_price'] ?? null;
                    $v['delivery_reason'] = $child['delivery_reason'] ?? '';
                }
            }
            unset($v);
            $item['variant_options'] = $this->buildVariantOptions($item);
        }
        unset($item);

        return $items;
    }

    /**
     * Import products into the local database (either from prefetched preview items or freshly fetched).
     */
    public function importProducts(
        array $asinsOrUrls,
        array $options = [],
        ?array $prefetchedItems = null
    ): array {
        @set_time_limit(600);
        $creds = $this->resolveCredentials($options['dataset_id'] ?? null);
        $zip = $this->sanitizeZipcode($options['zipcode'] ?? self::DEFAULT_ZIPCODE);
        $blockUndeliverable = true;

        if (!empty($prefetchedItems) && is_array($prefetchedItems)) {
            $items = $prefetchedItems;
        } else {
            $preview = $this->previewProducts(
                $asinsOrUrls,
                $zip,
                true,
                $creds['dataset_id']
            );
            $items = $preview['items'];
        }

        $imported = [];
        $skipped = [];
        $failed = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $asin = strtoupper(trim((string) ($item['asin'] ?? '')));
            $title = (string) ($item['title'] ?? "Amazon Product {$asin}");
            $deliveryStatus = (string) ($item['delivery_status'] ?? 'error');
            $deliverableToZip = !empty($item['deliverable_to_zip']);

            if ($deliveryStatus === 'error') {
                $failed[] = [
                    'asin' => $asin,
                    'title' => $title,
                    'error' => $item['delivery_reason'] ?? 'Dataset API error.',
                ];
                continue;
            }

            if ($blockUndeliverable && !$deliverableToZip) {
                $skipped[] = [
                    'asin' => $asin,
                    'title' => $title,
                    'delivery_status' => $deliveryStatus,
                    'reason' => $item['delivery_reason'] ?? "Not deliverable to ZIP {$zip}.",
                ];
                continue;
            }

            try {
                $product = $this->persistProduct($item, $options, $creds);
                $imported[] = [
                    'id' => $product->id,
                    'asin' => $asin,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'price' => (float) $product->price,
                    'stock_quantity' => (int) $product->stock_quantity,
                    'delivery_status' => $deliveryStatus,
                ];
            } catch (Throwable $e) {
                $failed[] = [
                    'asin' => $asin,
                    'title' => $title,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return [
            'zipcode' => $zip,
            'total' => count($items),
            'imported_count' => count($imported),
            'skipped_count' => count($skipped),
            'failed_count' => count($failed),
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
        ];
    }

    /**
     * Persist a normalized Dataset API item into Product / ProductImage / ProductVariant tables.
     */
    protected function persistProduct(array $item, array $options, array $creds): Product
    {
        $profitMarginPercent = (float) ($options['profit_margin_percent'] ?? 0.0);
        $markupType = ($options['markup_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage';
        $fixedMarkupAmount = (float) ($options['fixed_markup_amount'] ?? 0.0);
        $categoryId = !empty($options['category_id']) ? (int) $options['category_id'] : null;
        $defaultStock = !empty($options['default_stock']) ? max(1, (int) $options['default_stock']) : $creds['default_stock'];
        $status = in_array(($options['status'] ?? $creds['default_status']), ['published', 'draft'], true)
            ? ($options['status'] ?? $creds['default_status'])
            : 'published';

        $asin = strtoupper(trim((string) ($item['asin'] ?? '')));
        if ($asin === '') {
            throw new Exception('Missing Amazon ASIN for product persistence.');
        }

        AmazonMarketplace::assertStoreCurrency(
            AmazonMarketplace::currencyCode($item['currency'] ?? null) ?? AmazonMarketplace::currencyForUrl($item['url'] ?? null) ?? 'USD'
        );

        $costPrice = (float) ($item['price'] ?? 0.0);
        if ($costPrice <= 0 && !empty($item['lowest_other_seller_price'])) {
            $costPrice = (float) $item['lowest_other_seller_price'];
        }
        if ($costPrice <= 0 && !empty($item['variants']) && is_array($item['variants'])) {
            $positiveVarPrices = array_values(array_filter(array_map(
                fn($v) => (float) ($v['price'] ?? 0.0),
                $item['variants']
            ), fn($p) => $p > 0));
            if (!empty($positiveVarPrices)) {
                $costPrice = min($positiveVarPrices);
            }
        }

        if ($costPrice <= 0) {
            throw new Exception("Unable to determine a valid price for ASIN {$asin} (status: " . ($item['delivery_status'] ?? 'unknown') . ').');
        }

        // Without a chosen margin, importing again keeps the markup saved on the product, also 0 or below.
        $saved = Product::where('amazon_asin', $asin)->first();
        $given = $markupType === 'fixed' ? $fixedMarkupAmount : $profitMarginPercent;
        $priceRule = null;
        if ($saved) {
            $costs = [];
            foreach ((array) ($item['variants'] ?? []) as $v) {
                $costs[strtoupper(trim((string) ($v['asin'] ?? $asin)))] = (float) ($v['price'] ?? 0) ?: (float) ($v['lowest_other_seller_price'] ?? 0);
            }
            $priceRule = SyncPriceRule::startForAmazon($saved, $costs, $costPrice, $given == 0);
        }
        if ($given == 0 && $saved && $saved->sync_markup_value !== null) {
            $markupType = $saved->sync_markup_type === 'fixed' ? 'fixed' : 'percentage';
            $fixedMarkupAmount = $markupType === 'fixed' ? (float) $saved->sync_markup_value : 0.0;
            $profitMarginPercent = $markupType === 'fixed' ? 0.0 : (float) $saved->sync_markup_value;
        }
        // A new product without a margin gets the default one, as in AmazonImportService.
        if ($given == 0 && $saved?->sync_markup_value === null) {
            $markupType = 'percentage';
            $default = \App\Models\SiteSetting::getValue('default_markup_percent', 20);
            $profitMarginPercent = is_numeric($default) && (float) $default > 0 ? (float) $default : 20.0;
        }

        $salePrice = ($markupType === 'fixed')
            ? round(max(0.01, $costPrice + $fixedMarkupAmount), 2)
            : round(max(0.01, $costPrice * (1 + ($profitMarginPercent / 100))), 2);

        if ($priceRule && empty($item['variants'])) {
            $salePrice = $priceRule->check((float) $saved->price, $salePrice, $costPrice, $asin);
        }

        $listCost = (float) ($item['list_price'] ?? 0.0);
        if ($listCost > $costPrice) {
            $originalPrice = ($markupType === 'fixed')
                ? round($listCost + $fixedMarkupAmount, 2)
                : round($listCost * (1 + ($profitMarginPercent / 100)), 2);
        } else {
            $originalPrice = $salePrice;
        }

        return DB::transaction(function () use (
            $item,
            $asin,
            $costPrice,
            $salePrice,
            $originalPrice,
            $markupType,
            $fixedMarkupAmount,
            $profitMarginPercent,
            $categoryId,
            $defaultStock,
            $status,
            $creds,
            $priceRule
        ) {
            $sanitizedMainTitle = app(\App\Services\AmazonVariantTitleResolver::class)
                ->sanitizeAmazonTitle((string) ($item['title'] ?? ''));
            if ($sanitizedMainTitle !== '') {
                $item['title'] = $sanitizedMainTitle;
            }

            $existingAmazonProduct = Product::where('amazon_asin', $asin)->first();

            if ($existingAmazonProduct && !empty($existingAmazonProduct->slug)) {
                $slug = $existingAmazonProduct->slug;
            } else {
                $titleName = $item['title'] ?? ('amazon-product-' . $asin);
                $baseSlug = Str::limit(Str::slug($titleName), 120, '');
                if ($baseSlug === '') {
                    $baseSlug = 'amazon-product-' . strtolower($asin);
                }
                $slug = $baseSlug;
                while (Product::where('slug', $slug)->where('amazon_asin', '!=', $asin)->exists()) {
                    $slug = $baseSlug . '-' . Str::random(6);
                }
            }

            $targetCategoryId = $categoryId
                ?: ($existingAmazonProduct?->category_id)
                ?: (Category::query()->value('id') ?: 1);

            $brandId = $existingAmazonProduct?->brand_id ?: null;
            $rawBrand = trim((string) ($item['brand'] ?? ''));
            if ($rawBrand !== '' && !in_array(strtolower($rawBrand), ['generic', 'unknown', 'n/a', 'unbranded'], true)) {
                $brandName = Str::limit($rawBrand, 180, '');
                $brandSlug = Str::slug($brandName);
                if ($brandSlug !== '') {
                    $brand = Brand::firstOrCreate(
                        ['slug' => $brandSlug],
                        ['name' => $brandName, 'status' => 'active']
                    );
                    $brandId = $brand->id;
                }
            }

            $item = $this->ensureNestedVariantStructure($item);
            $variantOptions = $this->buildVariantOptions($item);

            $amazonUrl = $item['url'] ?? "https://www.amazon.com/dp/{$asin}";
            if ($creds['affiliate_tag'] !== '' && !str_contains($amazonUrl, 'tag=')) {
                $separator = str_contains($amazonUrl, '?') ? '&' : '?';
                $amazonUrl .= "{$separator}tag=" . urlencode($creds['affiliate_tag']);
            }

            $resolvedMarkupValue = $markupType === 'fixed' ? $fixedMarkupAmount : $profitMarginPercent;

            $realProductStock = $defaultStock;
            if (!empty($item['variants']) && is_array($item['variants'])) {
                $realProductStock = array_sum(array_map(function ($v) use ($defaultStock) {
                    if (isset($v['available']) && $v['available'] === false) {
                        return 0;
                    }
                    return isset($v['stock']) && is_numeric($v['stock']) ? max(0, (int) $v['stock']) : $defaultStock;
                }, $item['variants']));
            } elseif (isset($item['available']) && $item['available'] === false) {
                $realProductStock = 0;
            } elseif (isset($item['stock']) && is_numeric($item['stock'])) {
                $realProductStock = max(0, (int) $item['stock']);
            }

            $rating = min(5.0, max(0.0, round((float) ($item['rating'] ?? 0.0), 2)));
            $reviewCount = max(0, (int) ($item['review_count'] ?? 0));

            $sanitizer = app(\App\Services\AmazonContentSanitizer::class);
            $cleanDescription = $sanitizer->sanitizeDescriptionForProduct(
                $item['description'] ?? '',
                (string) ($item['title'] ?? '')
            );

            $productPayload = [
                'name' => $item['title'],
                'slug' => $slug,
                'description' => $cleanDescription,
                'short_description' => Str::limit(strip_tags($cleanDescription), 160),
                'price' => $salePrice,
                'original_price' => $originalPrice,
                'cost_per_item' => $costPrice,
                'sync_markup_type' => $markupType,
                'sync_markup_value' => $resolvedMarkupValue,
                'sku' => $item['sku'] ?? "AMZ-{$asin}",
                'stock_quantity' => $realProductStock,
                'category_id' => $targetCategoryId,
                'brand_id' => $brandId,
                // Importing again never publishes a product that an admin took offline.
                'status' => $existingAmazonProduct?->status ?: $status,
                'rating' => $rating,
                'review_count' => $reviewCount,
                'imported_rating' => $rating,
                'imported_review_count' => $reviewCount,
                'weight' => $item['weight'] ?? null,
                'weight_unit' => $item['weight_unit'] ?? 'kg',
                'width' => $item['width'] ?? null,
                'width_unit' => $item['width_unit'] ?? 'in',
                'height' => $item['height'] ?? null,
                'height_unit' => $item['height_unit'] ?? 'in',
                'variant_options' => $variantOptions,
                'is_physical' => array_key_exists('is_physical', $item) ? (bool) $item['is_physical'] : true,
                'is_amazon_product' => true,
                'import_source' => 'amazon',
                'amazon_asin' => $asin,
                'amazon_url' => $amazonUrl,
                'amazon_synced_at' => SyncClock::nowForDb(),
            ];

            try {
                $product = Product::updateOrCreate(['amazon_asin' => $asin], $productPayload);
            } catch (QueryException $e) {
                $existingProduct = Product::where('amazon_asin', $asin)
                    ->orWhere('sku', $productPayload['sku'])
                    ->first();

                if ($existingProduct) {
                    $existingProduct->update([
                        'name' => $item['title'],
                        'description' => $productPayload['description'],
                        'short_description' => $productPayload['short_description'],
                        'price' => $salePrice,
                        'original_price' => $originalPrice,
                        'cost_per_item' => $costPrice,
                        'sync_markup_type' => $markupType,
                        'sync_markup_value' => $resolvedMarkupValue,
                        'stock_quantity' => $realProductStock,
                        'brand_id' => $brandId ?: $existingProduct->brand_id,
                        'rating' => $rating,
                        'review_count' => $reviewCount,
                        'imported_rating' => $rating,
                        'imported_review_count' => $reviewCount,
                        'weight' => $productPayload['weight'] ?? $existingProduct->weight,
                        'weight_unit' => $productPayload['weight_unit'],
                        'width' => $productPayload['width'] ?? $existingProduct->width,
                        'width_unit' => $productPayload['width_unit'],
                        'height' => $productPayload['height'] ?? $existingProduct->height,
                        'height_unit' => $productPayload['height_unit'],
                        'variant_options' => $variantOptions ?? $existingProduct->variant_options,
                        'is_physical' => $productPayload['is_physical'],
                        'is_amazon_product' => true,
                        'import_source' => 'amazon',
                        'amazon_asin' => $asin,
                        'amazon_synced_at' => SyncClock::nowForDb(),
                    ]);
                    $product = $existingProduct;
                } else {
                    $productPayload['slug'] = Str::limit($slug, 90, '') . '-' . uniqid() . '-' . rand(100, 999);
                    $product = Product::create($productPayload);
                }
            }

            $product->recalculateRatingStats();

            if (!empty($item['images']) && is_array($item['images'])) {
                $newImgPaths = array_values(array_filter($item['images'], fn($u) => !empty($u)));
                $existingImgPaths = $product->images()->orderBy('id')->pluck('image_path')->all();

                if ($existingImgPaths !== $newImgPaths) {
                    $product->images()->delete();
                    foreach ($newImgPaths as $index => $imgUrl) {
                        ProductImage::create([
                            'product_id' => $product->id,
                            'image_path' => $imgUrl,
                            'is_primary' => $index === 0,
                            'sort_order' => $index,
                        ]);
                    }
                }
            }

            if (!empty($item['variants']) && is_array($item['variants'])) {
                $existingVariants = $product->variants()->get();
                $byAsin = [];
                $bySku = [];
                $byLabel = [];
                foreach ($existingVariants as $ev) {
                    if (!empty($ev->amazon_asin)) {
                        $byAsin[strtoupper(trim((string) $ev->amazon_asin))][] = $ev;
                    }
                    if (!empty($ev->sku)) {
                        $bySku[(string) $ev->sku] = $ev;
                    }
                    if (!empty($ev->combination_label)) {
                        $byLabel[strtolower(trim((string) $ev->combination_label))] = $ev;
                    }
                }

                $titleResolver = app(\App\Services\AmazonVariantTitleResolver::class);
                $siblingDims = [];
                if (is_array($variantOptions)) {
                    foreach ($variantOptions as $vo) {
                        if (!empty($vo['values']) && is_array($vo['values'])) {
                            $siblingDims[] = array_map('strval', $vo['values']);
                        }
                    }
                }
                $fallbackProductImage = !empty($item['images'][0]) ? trim((string) $item['images'][0]) : null;

                $keptIds = [];
                foreach ($item['variants'] as $v) {
                    $vStock = (isset($v['available']) && $v['available'] === false)
                        ? 0
                        : (isset($v['stock']) && is_numeric($v['stock']) ? max(0, (int) $v['stock']) : $defaultStock);

                    $vCost = (float) ($v['price'] ?? 0);
                    if ($vCost <= 0 && !empty($v['lowest_other_seller_price'])) {
                        $vCost = (float) $v['lowest_other_seller_price'];
                    }
                    if ($vCost <= 0 && $vStock > 0) {
                        $vCost = $costPrice;
                    }

                    $vPrice = ($markupType === 'fixed')
                        ? round(max(0.01, $vCost + $fixedMarkupAmount), 2)
                        : round(max(0.01, $vCost * (1 + ($profitMarginPercent / 100))), 2);

                    // Match AmazonImportService: never copy parent price onto out-of-stock variants without a source price
                    if ($vPrice <= 0 && $vStock > 0) {
                        $vPrice = $salePrice;
                    } elseif ($vCost <= 0 && $vStock <= 0) {
                        $vPrice = 0.0;
                    }

                    $vLabel = $v['title'] ?? 'Default Title';
                    $vSku = $v['sku'] ?? ($product->sku . '-' . ($v['id'] ?? Str::random(4)));

                    $isDefaultPlaceholder = in_array(strtolower(trim($vLabel)), ['default', 'default title', 'default variant', 'one size'], true);
                    $rawColorCandidate = $v['attributes']['Color'] ?? $v['attributes']['Colour'] ?? null;
                    if ($rawColorCandidate === null && !empty($v['attributes']) && is_array($v['attributes'])) {
                        foreach ($v['attributes'] as $attrK => $attrV) {
                            if ($sanitizer->isColorAttributeName((string) $attrK)) {
                                $rawColorCandidate = (string) $attrV;
                                break;
                            }
                        }
                    }
                    $vColor = ($rawColorCandidate !== null && $sanitizer->isGenuineColorValue((string) $rawColorCandidate))
                        ? trim((string) $rawColorCandidate)
                        : null;
                    $vAsin = $v['asin'] ?? $asin;
                    $vAsinKey = strtoupper(trim((string) $vAsin));

                    $vOptionVals = !empty($v['attributes']) && is_array($v['attributes'])
                        ? array_values(array_filter(array_map('strval', $v['attributes'])))
                        : ($isDefaultPlaceholder ? [] : array_map('trim', preg_split('/\s+\/\s+|\s*\|\s*/', (string) $vLabel)));

                    $rawProductTitle = !empty($v['product_title']) ? trim((string) $v['product_title']) : null;
                    $resolvedTitle = $titleResolver->resolve(
                        $rawProductTitle,
                        (string) ($item['title'] ?? $product->name ?? ''),
                        $vOptionVals,
                        $siblingDims
                    );
                    $vProductTitle = $resolvedTitle['title'] !== ''
                        ? Str::limit($resolvedTitle['title'], 500, '')
                        : null;

                    $vImage = !empty($v['image']) ? trim((string) $v['image']) : $fallbackProductImage;

                    $vSize = $v['attributes']['Size'] ?? $v['attributes']['size'] ?? null;
                    if (empty($vSize) && !empty($v['attributes']) && is_array($v['attributes'])) {
                        foreach ($v['attributes'] as $attrK => $attrV) {
                            $cleanAttrV = trim((string) $attrV);
                            if ($cleanAttrV !== '' && (
                                stripos((string) $attrK, 'size') !== false ||
                                preg_match('/\b(?:fl\s*oz|oz|ounces?|ml|liters?|pound|pounds?|lb|lbs|size\s*\d+|newborn|preemie|small|medium|large|x-?large)\b|\d+\'\s*[x×]\s*\d+\'/i', $cleanAttrV)
                            )) {
                                $vSize = $cleanAttrV;
                                break;
                            }
                        }
                    }
                    if (empty($vSize) && str_contains((string) $vLabel, ' / ')) {
                        foreach (explode(' / ', (string) $vLabel) as $seg) {
                            $seg = trim($seg);
                            if ($seg !== '' && preg_match('/\b(?:fl\s*oz|oz|ounces?|ml|liters?|pound|pounds?|lb|lbs|size\s*\d+|newborn|preemie|small|medium|large|x-?large)\b|\d+\'\s*[x×]\s*\d+\'/i', $seg)) {
                                $vSize = $seg;
                                break;
                            }
                        }
                    }

                    $vImages = [];
                    if (!empty($v['images']) && is_array($v['images'])) {
                        foreach ($v['images'] as $gImg) {
                            $gUrl = is_string($gImg) ? trim($gImg) : '';
                            if ($gUrl !== '' && str_starts_with($gUrl, 'http')) {
                                $vImages[] = $gUrl;
                            }
                        }
                    }
                    if (!empty($vImage) && str_starts_with((string) $vImage, 'http') && !in_array($vImage, $vImages, true)) {
                        array_unshift($vImages, (string) $vImage);
                    }
                    $vImages = array_slice(array_values(array_unique($vImages)), 0, 8);

                    $payload = [
                        'combination_label' => $vLabel,
                        'title' => $vProductTitle,
                        'price' => $vPrice,
                        'discount_price' => null,
                        'sku' => $vSku,
                        'stock' => $vStock,
                        'available_quantity' => $vStock,
                        'color' => $vColor,
                        'size' => $vSize,
                        'image' => $vImage,
                        'images' => count($vImages) > 1 ? $vImages : null,
                        'amazon_asin' => $vAsin,
                        'amazon_variant_sku' => $vSku,
                    ];

                    $matched = null;
                    if (!empty($byAsin[$vAsinKey])) {
                        foreach ($byAsin[$vAsinKey] as $candidate) {
                            if (!in_array($candidate->id, $keptIds, true)) {
                                $matched = $candidate;
                                break;
                            }
                        }
                    }
                    if (!$matched && isset($bySku[$vSku]) && !in_array($bySku[$vSku]->id, $keptIds, true)) {
                        $matched = $bySku[$vSku];
                    }
                    $labelKey = strtolower(trim((string) $vLabel));
                    if (!$matched && $labelKey !== '' && isset($byLabel[$labelKey]) && !in_array($byLabel[$labelKey]->id, $keptIds, true)) {
                        $matched = $byLabel[$labelKey];
                    }

                    if ($matched) {
                        if ($priceRule && $vCost > 0) {
                            $payload['price'] = $priceRule->check((float) $matched->price, $vPrice, $vCost, (string) $vAsin);
                        }
                        if ($rawProductTitle === null && !empty($matched->title) && strcasecmp((string) $matched->title, (string) $product->name) !== 0) {
                            $existingResolved = $titleResolver->resolve(
                                (string) $matched->title,
                                (string) ($item['title'] ?? $product->name ?? ''),
                                $vOptionVals,
                                $siblingDims
                            );
                            $payload['title'] = Str::limit($existingResolved['title'], 500, '');
                        }
                        if (empty($payload['image']) && !empty($matched->image)) {
                            $payload['image'] = $matched->image;
                        }
                        if (empty($payload['images']) && !empty($matched->images)) {
                            $payload['images'] = $matched->images;
                        }
                        $matched->update($payload);
                        $keptIds[] = $matched->id;
                    } else {
                        $created = ProductVariant::create(array_merge(['product_id' => $product->id], $payload));
                        $keptIds[] = $created->id;
                    }
                }

                // Soft-disable variants omitted from this sync instead of deleting them
                if (!empty($keptIds)) {
                    $missingVariants = $product->variants()->whereNotIn('id', $keptIds)->get();
                    foreach ($missingVariants as $mv) {
                        $mv->update([
                            'stock' => 0,
                            'available_quantity' => 0,
                        ]);
                    }
                }
            }

            $product->syncLowestVariantPrice();
            AmazonImportService::finishPriceRule($product, $priceRule);

            return $product;
        });
    }

    /**
     * Build variant_options JSON from normalized variants (matches AmazonImportService sorting & structure).
     */
    protected function buildVariantOptions(array $item): ?array
    {
        if (empty($item['variants']) || !is_array($item['variants'])) {
            return null;
        }

        $optionsCollector = [];
        foreach ($item['variants'] as $v) {
            if (empty($v['attributes']) || !is_array($v['attributes'])) {
                continue;
            }
            foreach ($v['attributes'] as $optName => $val) {
                $cleanOpt = trim((string) $optName);
                $cleanVal = trim((string) $val);
                if ($cleanOpt !== '' && $cleanVal !== '') {
                    $optionsCollector[ucfirst($cleanOpt)][$cleanVal] = true;
                }
            }
        }

        if (empty($optionsCollector)) {
            return null;
        }

        $formatted = [];
        foreach ($optionsCollector as $optName => $valsMap) {
            $vals = array_map('strval', array_values(array_keys($valsMap)));
            // Sort numeric counts (e.g. 32, 96, 164, 198) or "Size N" labels naturally
            $allNumeric = count($vals) > 1 && collect($vals)->every(fn($v) => is_numeric(trim((string) $v)));
            if ($allNumeric) {
                usort($vals, fn($a, $b) => (float) $a <=> (float) $b);
            } else {
                $hasNumberedSizes = count($vals) > 1 && collect($vals)->contains(fn($v) => (bool) preg_match('/^size\s+\d+/i', (string) $v));
                if ($hasNumberedSizes) {
                    usort($vals, fn($a, $b) => strnatcasecmp((string) $a, (string) $b));
                }
            }
            $formatted[] = [
                'name' => ucfirst($optName),
                'values' => $vals,
            ];
        }

        return $formatted;
    }

    /**
     * Ensure prefetched Dataset API items also carry full nested variant attributes & " / " labels
     * when raw_record contains variations_values (e.g., if previewed before or sent from UI).
     */
    protected function ensureNestedVariantStructure(array $item): array
    {
        if (empty($item['variants']) || !is_array($item['variants'])) {
            return $item;
        }

        $rawRec = is_array($item['raw_record'] ?? null) ? $item['raw_record'] : [];
        $dimensionDefs = $this->extractDimensionDefinitions($rawRec);
        if (empty($dimensionDefs)) {
            return $item;
        }

        $rawVariationsByAsin = [];
        if (!empty($rawRec['variations']) && is_array($rawRec['variations'])) {
            foreach ($rawRec['variations'] as $rv) {
                if (is_array($rv) && !empty($rv['asin'])) {
                    $rawVariationsByAsin[strtoupper(trim((string) $rv['asin']))] = $rv;
                }
            }
        }

        foreach ($item['variants'] as &$v) {
            if (!is_array($v)) {
                continue;
            }
            $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
            $existingAttrs = is_array($v['attributes'] ?? null) ? $v['attributes'] : [];
            if (count($existingAttrs) >= count($dimensionDefs) && str_contains((string) ($v['title'] ?? ''), ' / ')) {
                continue;
            }

            $sourceVar = $rawVariationsByAsin[$vAsin] ?? [
                'name' => $v['title'] ?? '',
                'attributes' => $existingAttrs,
            ];
            $rebuiltAttrs = $this->extractVariationAttributes($sourceVar, $dimensionDefs);
            if (!empty($rebuiltAttrs)) {
                $v['attributes'] = $rebuiltAttrs;
                $v['title'] = implode(' / ', array_values($rebuiltAttrs));
            }
        }
        unset($v);

        return $item;
    }

    /**
     * Extract ordered multi-dimensional option definitions from Bright Data Dataset record
     * (`variations_values` / `variant_attributes`).
     *
     * @return array<int, array{name: string, key: string, values: array<int, string>, values_by_len_desc: array<int, string>}>
     */
    protected function extractDimensionDefinitions(array $rec): array
    {
        $defs = [];
        $rawDims = $rec['variations_values'] ?? null;
        if (!is_array($rawDims) || empty($rawDims)) {
            return [];
        }

        if (array_is_list($rawDims)) {
            foreach ($rawDims as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $dimName = trim((string) ($entry['variant_name'] ?? $entry['name'] ?? $entry['label'] ?? ''));
                $dimName = rtrim($dimName, ':');
                $rawVals = $entry['values'] ?? [];
                if ($dimName === '' || !is_array($rawVals)) {
                    continue;
                }
                $vals = [];
                foreach ($rawVals as $rv) {
                    $cleanVal = is_array($rv)
                        ? trim((string) ($rv['value'] ?? $rv['name'] ?? $rv['label'] ?? ''))
                        : trim((string) $rv);
                    if ($cleanVal !== '' && !in_array($cleanVal, $vals, true)) {
                        $vals[] = $cleanVal;
                    }
                }
                if (empty($vals)) {
                    continue;
                }
                $byLenDesc = $vals;
                usort($byLenDesc, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
                $defs[] = [
                    'name' => ucfirst($dimName),
                    'key' => $this->normalizeDimensionKey($dimName),
                    'values' => $vals,
                    'values_by_len_desc' => $byLenDesc,
                ];
            }
        } else {
            foreach ($rawDims as $dimName => $rawVals) {
                $cleanName = rtrim(trim((string) $dimName), ':');
                if ($cleanName === '' || !is_array($rawVals)) {
                    continue;
                }
                $vals = [];
                foreach ($rawVals as $rv) {
                    $cleanVal = trim((string) $rv);
                    if ($cleanVal !== '' && !in_array($cleanVal, $vals, true)) {
                        $vals[] = $cleanVal;
                    }
                }
                if (empty($vals)) {
                    continue;
                }
                $byLenDesc = $vals;
                usort($byLenDesc, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
                $defs[] = [
                    'name' => ucfirst($cleanName),
                    'key' => $this->normalizeDimensionKey($cleanName),
                    'values' => $vals,
                    'values_by_len_desc' => $byLenDesc,
                ];
            }
        }

        return $defs;
    }

    /**
     * Extract full ordered multi-dimensional attributes for a single Bright Data variation entry.
     *
     * Bright Data typically concatenates all dimension values into `variation.name` (space-separated)
     * while only exposing `color` / `size` as dedicated fields. Using `variations_values`, we decompose
     * every dimension cleanly so nested variants match AmazonScraperService (Link/Catalog) output.
     */
    protected function extractVariationAttributes(array $v, array $dimensionDefs): array
    {
        $explicitFieldMap = [
            'color' => 'Color',
            'colour' => 'Color',
            'size' => 'Size',
            'style' => 'Style',
            'unit_count' => 'Unit Count',
            'flavor' => 'Flavor',
            'scent' => 'Scent',
            'pattern' => 'Pattern',
            'material' => 'Material',
            'capacity' => 'Capacity',
            'edition' => 'Edition',
            'configuration' => 'Configuration',
            'format' => 'Format',
            'model' => 'Model',
            'pack' => 'Pack',
            'count' => 'Count',
            'length' => 'Length',
            'width' => 'Width',
            'weight' => 'Weight',
            'finish' => 'Finish',
            'design' => 'Design',
        ];

        $explicitAttrs = [];
        if (!empty($v['attributes']) && is_array($v['attributes'])) {
            foreach ($v['attributes'] as $ak => $av) {
                $cleanK = rtrim(trim((string) $ak), ':');
                $cleanV = is_scalar($av) ? trim((string) $av) : '';
                if ($cleanK !== '' && $cleanV !== '') {
                    $explicitAttrs[ucfirst($cleanK)] = $cleanV;
                }
            }
        }
        foreach ($explicitFieldMap as $fieldKey => $displayLabel) {
            if (!empty($v[$fieldKey]) && is_scalar($v[$fieldKey])) {
                $cleanV = trim((string) $v[$fieldKey]);
                if ($cleanV !== '' && !isset($explicitAttrs[$displayLabel])) {
                    $explicitAttrs[$displayLabel] = $cleanV;
                }
            }
        }

        $rawName = trim((string) ($v['name'] ?? $v['title'] ?? ''));

        // If Bright Data provided variations_values, map every dimension in canonical order
        if (!empty($dimensionDefs)) {
            $matched = [];
            $unmappedExplicit = [];

            // 1. Bind explicit fields to matching dimensions
            foreach ($explicitAttrs as $attrName => $attrVal) {
                $boundDim = $this->findMatchingDimensionForAttribute($attrName, $attrVal, $dimensionDefs, $matched);
                if ($boundDim !== null) {
                    $matched[$boundDim['name']] = $boundDim['canonical_value'];
                } else {
                    $unmappedExplicit[$attrName] = $attrVal;
                }
            }

            // 2. If not all dimensions are bound yet and we have a combined variation name, decompose it
            if (count($matched) < count($dimensionDefs) && $rawName !== '') {
                $ordered = $this->matchOrderedDimensionSequence($rawName, $dimensionDefs, $matched);
                if ($ordered !== null) {
                    $matched = $ordered;
                } else {
                    // Fallback: strip already-matched values, match remaining dimensions longest-first, then residual
                    $residual = $this->normalizeSpaces($rawName);
                    foreach ($matched as $mVal) {
                        $residual = $this->stripValueFromText($residual, $mVal);
                    }

                    foreach ($dimensionDefs as $dim) {
                        $dName = $dim['name'];
                        if (isset($matched[$dName])) {
                            continue;
                        }
                        foreach ($dim['values_by_len_desc'] as $candidate) {
                            if ($this->textContainsValue($residual, $candidate)) {
                                $matched[$dName] = $candidate;
                                $residual = $this->stripValueFromText($residual, $candidate);
                                break;
                            }
                        }
                    }

                    // If exactly one dimension is still missing and clean residual text remains, assign it
                    $missingDims = array_values(array_filter(
                        $dimensionDefs,
                        fn($d) => !isset($matched[$d['name']])
                    ));
                    $cleanResidual = trim($residual, " \t\n\r\0\x0B/|-_,");
                    if (count($missingDims) === 1 && $cleanResidual !== '') {
                        $matched[$missingDims[0]['name']] = $cleanResidual;
                    }
                }
            }

            // Emit attributes strictly in canonical variations_values order
            $orderedAttrs = [];
            foreach ($dimensionDefs as $dim) {
                if (isset($matched[$dim['name']]) && $matched[$dim['name']] !== '') {
                    $orderedAttrs[$dim['name']] = $matched[$dim['name']];
                }
            }
            foreach ($unmappedExplicit as $ek => $ev) {
                if (!isset($orderedAttrs[$ek])) {
                    $orderedAttrs[$ek] = $ev;
                }
            }

            if (!empty($orderedAttrs)) {
                return $orderedAttrs;
            }
        }

        // Fallback when variations_values is absent
        if (!empty($explicitAttrs)) {
            if (count($explicitAttrs) === 1 && $rawName !== '') {
                $onlyVal = reset($explicitAttrs);
                $leftover = trim($this->stripValueFromText($this->normalizeSpaces($rawName), $onlyVal), " \t\n\r\0\x0B/|-_,");
                if ($leftover !== '' && strcasecmp($leftover, $rawName) !== 0 && strcasecmp($leftover, $onlyVal) !== 0) {
                    return array_merge(['Option' => $leftover], $explicitAttrs);
                }
            }
            return $explicitAttrs;
        }

        if ($rawName !== '' && str_contains($rawName, ' / ')) {
            $parts = array_values(array_filter(array_map('trim', explode(' / ', $rawName)), fn($p) => $p !== ''));
            if (count($parts) > 1) {
                $splitAttrs = [];
                foreach ($parts as $pIdx => $part) {
                    $splitAttrs['Option ' . ($pIdx + 1)] = $part;
                }
                return $splitAttrs;
            }
        }

        return $rawName !== '' ? ['Option' => $rawName] : [];
    }

    /**
     * Backtracking match of a concatenated variation name against ordered dimension definitions.
     */
    protected function matchOrderedDimensionSequence(
        string $rawName,
        array $dimensionDefs,
        array $preMatched,
        int $dimIndex = 0,
        ?string $remaining = null,
        array $current = []
    ): ?array {
        if ($remaining === null) {
            $remaining = $this->normalizeSpaces($rawName);
        }

        if ($dimIndex >= count($dimensionDefs)) {
            $leftover = trim($remaining, " \t\n\r\0\x0B/|-_,");
            return $leftover === '' ? $current : null;
        }

        $dim = $dimensionDefs[$dimIndex];
        $dimName = $dim['name'];
        $candidates = isset($preMatched[$dimName])
            ? [$preMatched[$dimName]]
            : $dim['values_by_len_desc'];

        foreach ($candidates as $cand) {
            $after = $this->consumeLeadingValue($remaining, $cand);
            if ($after !== null) {
                $next = $current;
                $next[$dimName] = $cand;
                $solved = $this->matchOrderedDimensionSequence($rawName, $dimensionDefs, $preMatched, $dimIndex + 1, $after, $next);
                if ($solved !== null) {
                    return $solved;
                }
            }
        }

        return null;
    }

    /**
     * Consume a candidate value from the start of a normalized string (case-insensitive, word/separator safe).
     */
    protected function consumeLeadingValue(string $text, string $candidate): ?string
    {
        $cleanText = ltrim($text, " \t/|-_,");
        $cleanCand = $this->normalizeSpaces($candidate);
        if ($cleanCand === '' || $cleanText === '') {
            return null;
        }

        $pattern = '/^' . preg_quote($cleanCand, '/') . '(?:$|[\s\/,\|\-]+)/iu';
        if (preg_match($pattern, $cleanText, $m)) {
            return ltrim(substr($cleanText, strlen($m[0])), " \t/|-_,");
        }

        return null;
    }

    /**
     * Check whether a candidate value appears in text on clean token boundaries.
     */
    protected function textContainsValue(string $text, string $candidate): bool
    {
        $cleanCand = $this->normalizeSpaces($candidate);
        if ($cleanCand === '' || $text === '') {
            return false;
        }

        $pattern = '/(?:^|[\s\/,\|\-])' . preg_quote($cleanCand, '/') . '(?:$|[\s\/,\|\-])/iu';
        return (bool) preg_match($pattern, $text);
    }

    /**
     * Remove one occurrence of a matched dimension value from text.
     */
    protected function stripValueFromText(string $text, string $value): string
    {
        $cleanVal = $this->normalizeSpaces($value);
        if ($cleanVal === '' || $text === '') {
            return $text;
        }

        $pattern = '/(?:^|[\s\/,\|\-])' . preg_quote($cleanVal, '/') . '(?:$|[\s\/,\|\-])/iu';
        $replaced = preg_replace($pattern, ' ', $text, 1);
        return $this->normalizeSpaces($replaced ?? $text);
    }

    /**
     * Find which dimension definition corresponds to an explicit attribute name/value pair.
     *
     * @return array{name: string, canonical_value: string}|null
     */
    protected function findMatchingDimensionForAttribute(
        string $attrName,
        string $attrVal,
        array $dimensionDefs,
        array $alreadyMatched
    ): ?array {
        $attrKey = $this->normalizeDimensionKey($attrName);
        $attrValNorm = strtolower($this->normalizeSpaces($attrVal));

        // Pass 1: Match by dimension name AND/OR exact value membership
        foreach ($dimensionDefs as $dim) {
            if (isset($alreadyMatched[$dim['name']])) {
                continue;
            }
            $nameMatches = ($dim['key'] === $attrKey)
                || str_starts_with($dim['key'], $attrKey)
                || str_starts_with($attrKey, $dim['key']);

            $canonicalVal = null;
            foreach ($dim['values'] as $dv) {
                if (strtolower($this->normalizeSpaces($dv)) === $attrValNorm) {
                    $canonicalVal = $dv;
                    break;
                }
            }

            if ($nameMatches && $canonicalVal !== null) {
                return ['name' => $dim['name'], 'canonical_value' => $canonicalVal];
            }
        }

        // Pass 2: Value membership alone (handles e.g. Bright Data putting flavor in `color` or count in `size`)
        foreach ($dimensionDefs as $dim) {
            if (isset($alreadyMatched[$dim['name']])) {
                continue;
            }
            foreach ($dim['values'] as $dv) {
                if (strtolower($this->normalizeSpaces($dv)) === $attrValNorm) {
                    return ['name' => $dim['name'], 'canonical_value' => $dv];
                }
            }
        }

        // Pass 3: Dimension name match alone (new value not listed in variations_values)
        foreach ($dimensionDefs as $dim) {
            if (isset($alreadyMatched[$dim['name']])) {
                continue;
            }
            if ($dim['key'] === $attrKey || str_starts_with($dim['key'], $attrKey)) {
                return ['name' => $dim['name'], 'canonical_value' => $attrVal];
            }
        }

        return null;
    }

    protected function normalizeDimensionKey(string $name): string
    {
        $clean = strtolower(trim($name));
        $clean = preg_replace('/\bname\b/', '', $clean);
        $clean = preg_replace('/[^a-z0-9]+/', '', (string) $clean);
        if ($clean === 'colour') {
            return 'color';
        }
        return $clean;
    }

    protected function normalizeSpaces(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /**
     * Extract authoritative attributes for the currently loaded ASIN from Bright Data's `variant_attributes`.
     *
     * Example: [{"name":"Flavor Name","value":"Variety Pack - 3 Flavors"},{"name":"Size","value":"16 Ounce (Pack of 3)"}]
     */
    protected function extractCurrentVariantAttributes(array $rec): array
    {
        $raw = $rec['variant_attributes'] ?? null;
        if (!is_array($raw) || empty($raw)) {
            return [];
        }

        $attrs = [];
        if (array_is_list($raw)) {
            foreach ($raw as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $k = rtrim(trim((string) ($entry['name'] ?? $entry['variant_name'] ?? $entry['type'] ?? '')), ':');
                $v = is_scalar($entry['value'] ?? null) ? trim((string) $entry['value']) : '';
                if ($k !== '' && $v !== '') {
                    $attrs[ucfirst($k)] = $v;
                }
            }
        } else {
            foreach ($raw as $k => $v) {
                $cleanK = rtrim(trim((string) $k), ':');
                $cleanV = is_scalar($v) ? trim((string) $v) : '';
                if ($cleanK !== '' && $cleanV !== '') {
                    $attrs[ucfirst($cleanK)] = $cleanV;
                }
            }
        }

        return $attrs;
    }

    /**
     * Detect whether an offer in other_sellers_prices is an AmazonFresh / Whole Foods local grocery offer.
     */
    protected function isLocalGroceryOffer(array $offer): bool
    {
        $haystack = strtolower(trim(
            (string) ($offer['seller_name'] ?? '') . ' ' .
            (string) ($offer['ships_from'] ?? '') . ' ' .
            (string) ($offer['seller_url'] ?? '') . ' ' .
            (string) ($offer['delivery'] ?? '')
        ));

        return (bool) preg_match(
            '/amazon\s*fresh|whole\s*foods|alm\/storefront|2-hour delivery|free grocery delivery|orders over \$100/i',
            $haystack
        );
    }

    /**
     * Sanitize Bright Data double-concatenated variation prices (e.g. 3993.99 -> 3.99, 8998.99 -> 8.99).
     */
    protected function sanitizeVariationPrice(float $vPrice, float $referencePrice = 0.0): float
    {
        if ($vPrice >= 500 && ($referencePrice <= 0 || $vPrice > $referencePrice * 10)) {
            $digits = str_replace('.', '', number_format($vPrice, 2, '.', ''));
            $len = strlen($digits);
            if ($len >= 6 && $len % 2 === 0) {
                $half = intdiv($len, 2);
                $h1 = substr($digits, 0, $half);
                $h2 = substr($digits, $half);
                if ($h1 === $h2) {
                    return round(((float) $h1) / 100, 2);
                }
            }
        }

        return $vPrice;
    }

    /**
     * Parse numeric price safely from float, int, or formatted string.
     */
    protected function parseNumericPrice($raw): float
    {
        if ($raw === null || $raw === '' || is_bool($raw)) {
            return 0.0;
        }
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
            return $val > 0 ? round($val, 2) : 0.0;
        }
        if (is_string($raw) && preg_match('/[\d,]+(?:\.\d+)?/', $raw, $m)) {
            $val = (float) str_replace(',', '', $m[0]);
            return $val > 0 ? round($val, 2) : 0.0;
        }
        return 0.0;
    }

    /**
     * Extract physical weight/dimensions from Bright Data Dataset fields.
     */
    protected function extractPhysicalDimensions(array $rec, array $specifications): array
    {
        $weight = null;
        $weightUnit = 'kg';
        $width = null;
        $widthUnit = 'in';
        $height = null;
        $heightUnit = 'in';

        $rawWeight = trim((string) ($rec['item_weight'] ?? $specifications['Item Weight'] ?? $specifications['Package Weight'] ?? ''));
        if ($rawWeight !== '' && preg_match('/([\d.]+)\s*(ounces?|oz|pounds?|lbs?|kilograms?|kgs?|grams?|g)\b/i', $rawWeight, $wm)) {
            $val = (float) $wm[1];
            $unit = strtolower($wm[2]);
            if (str_starts_with($unit, 'oz') || str_starts_with($unit, 'ounce')) {
                $weight = round($val * 0.0283495, 3);
            } elseif (str_starts_with($unit, 'lb') || str_starts_with($unit, 'pound')) {
                $weight = round($val * 0.453592, 3);
            } elseif ($unit === 'g' || str_starts_with($unit, 'gram')) {
                $weight = round($val / 1000, 3);
            } else {
                $weight = round($val, 3);
            }
        }

        $rawDims = trim((string) ($rec['product_dimensions'] ?? $specifications['Product Dimensions'] ?? $specifications['Package Dimensions'] ?? ''));
        if ($rawDims !== '' && preg_match('/([\d.]+)\s*[x×]\s*([\d.]+)\s*[x×]\s*([\d.]+)/i', $rawDims, $dm)) {
            $width = round((float) $dm[2], 2);
            $height = round((float) $dm[3], 2);
            if (preg_match('/\b(cm|centimeters?)\b/i', $rawDims)) {
                $widthUnit = 'cm';
                $heightUnit = 'cm';
            }
        }

        return [
            'weight' => $weight,
            'weight_unit' => $weightUnit,
            'width' => $width,
            'width_unit' => $widthUnit,
            'height' => $height,
            'height_unit' => $heightUnit,
        ];
    }
}
