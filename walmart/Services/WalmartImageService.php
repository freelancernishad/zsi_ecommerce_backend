<?php

namespace Walmart\Services;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\Helpers\WalmartHelper;
use Walmart\Interfaces\WalmartProviderInterface;

class WalmartImageService
{
    /**
     * Synchronize product images respecting provider licensing rules, preserving order,
     * setting primary image cleanly, and avoiding duplicates.
     */
    public function syncProductImages(
        Product $product,
        WalmartProductDTO $dto,
        WalmartProviderInterface $provider,
        array $settings
    ): array {
        $warnings = [];

        $canHotlink = $provider->allowsImageHotlinking();
        $canStoreLocally = $provider->allowsImageStorage();

        if (!$canHotlink && !$canStoreLocally) {
            $warnings[] = 'Provider terms do not permit importing or referencing product images.';
            return ['saved_count' => 0, 'mode' => 'skipped', 'warnings' => $warnings];
        }

        $orderedUrls = $this->collectUniqueHttpsUrls($dto);
        if (empty($orderedUrls)) {
            return ['saved_count' => 0, 'mode' => 'none', 'warnings' => $warnings];
        }

        $requestedMode = (string) ($settings['image_mode'] ?? 'reference_url');
        $useLocalStorage = ($requestedMode === 'local_storage') && $canStoreLocally;

        if ($requestedMode === 'local_storage' && !$canStoreLocally) {
            $warnings[] = 'Local image storage is disabled because the active Walmart provider does not permit image mirroring; referencing verified CDN URLs instead.';
        }

        $resolvedPaths = [];
        foreach ($orderedUrls as $index => $url) {
            if ($useLocalStorage) {
                $stored = $this->downloadAndStoreImage($url, $product->id, $index);
                if ($stored !== null) {
                    $resolvedPaths[] = $stored;
                } elseif ($canHotlink) {
                    $resolvedPaths[] = $url;
                }
            } else {
                $resolvedPaths[] = $url;
            }
        }

        $resolvedPaths = array_values(array_unique(array_filter($resolvedPaths)));
        if (empty($resolvedPaths)) {
            $warnings[] = 'No valid product images could be processed.';
            return ['saved_count' => 0, 'mode' => $useLocalStorage ? 'local_storage' : 'reference_url', 'warnings' => $warnings];
        }

        // Replace existing product images cleanly to preserve order and avoid duplicates
        ProductImage::where('product_id', $product->id)->delete();

        foreach ($resolvedPaths as $index => $imagePath) {
            ProductImage::create([
                'product_id' => $product->id,
                'image_path' => $imagePath,
                'is_primary' => $index === 0,
            ]);
        }

        return [
            'saved_count' => count($resolvedPaths),
            'mode' => $useLocalStorage ? 'local_storage' : 'reference_url',
            'warnings' => $warnings,
        ];
    }

    /**
     * Collect ordered, deduplicated HTTPS image URLs from DTO.
     *
     * @return string[]
     */
    protected function collectUniqueHttpsUrls(WalmartProductDTO $dto): array
    {
        $candidates = [];
        if ($dto->mainImage) {
            $candidates[] = $dto->mainImage;
        }
        foreach ($dto->galleryImages as $img) {
            $candidates[] = $img;
        }

        $unique = [];
        foreach ($candidates as $raw) {
            $url = trim((string) $raw);
            if ($url === '' || !str_starts_with($url, 'https://')) {
                continue;
            }
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }
            if (!in_array($url, $unique, true)) {
                $unique[] = $url;
            }
        }

        return $unique;
    }

    /**
     * Safely download and store an image only when provider permits local storage.
     */
    protected function downloadAndStoreImage(string $url, int $productId, int $index): ?string
    {
        try {
            $validatedUrl = WalmartHelper::validateExternalApiBaseUrl($url);
            $response = Http::timeout(10)->get($validatedUrl);
            if (!$response->successful()) {
                return null;
            }

            $bytes = $response->body();
            if (strlen($bytes) < 100 || strlen($bytes) > 5 * 1024 * 1024) {
                return null;
            }

            $mime = strtolower(explode(';', (string) ($response->header('Content-Type') ?: ''))[0]);
            $ext = match ($mime) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                default => 'jpg',
            };

            if (!str_starts_with($mime, 'image/')) {
                return null;
            }

            $relativePath = "products/walmart/{$productId}/img_{$index}_" . Str::random(8) . ".{$ext}";
            Storage::disk('public')->put($relativePath, $bytes);

            return Storage::disk('public')->url($relativePath);
        } catch (Throwable $e) {
            Log::warning('Walmart image download skipped', [
                'tenant' => WalmartHelper::tenantKey(),
                'product_id' => $productId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
