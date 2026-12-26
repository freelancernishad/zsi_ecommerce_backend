<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Downloads an image from a visitor-supplied URL without letting that URL reach
 * this server's own or internal network (SSRF).
 */
class SafeRemoteImage
{
    private const MAX_REDIRECTS = 3;

    /** A picture needs about 4 bytes of memory per pixel once it is opened. */
    private const MAX_PIXELS = 25_000_000;

    /** Reads only the header of the picture, so a huge picture is refused before it is opened. */
    public static function fitsPixelLimit(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        return $info !== false && $info[0] * $info[1] <= self::MAX_PIXELS;
    }

    /**
     * @return array{bytes: string, mime: string}|null Null when the URL is not allowed or is not an image.
     */
    public function fetch(string $url, int $maxBytes = 5 * 1024 * 1024, int $timeout = 8): ?array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->allowedTarget($url);
            if ($target === null) {
                return null;
            }

            $response = $this->prepare(Http::withOptions([
                'progress' => function ($total, $downloaded) use ($maxBytes) {
                    if ($downloaded > $maxBytes) {
                        throw new \RuntimeException('Remote image is too large.');
                    }
                },
            ]), $target, $maxBytes, $timeout)->get($url);

            if ($response->redirect()) {
                $url = $this->redirectTarget($url, $response);
                if ($url === null) {
                    return null;
                }
                continue;
            }

            return $this->imageFrom($response, $maxBytes);
        }

        return null;
    }

    /**
     * Download several images at the same time, with the same checks as fetch().
     *
     * @param array<array-key, string> $urls
     * @return array<array-key, array{bytes: string, mime: string}|null> Same keys as $urls.
     */
    public function fetchMany(array $urls, int $maxBytes = 5 * 1024 * 1024, int $timeout = 7): array
    {
        $images = array_fill_keys(array_keys($urls), null);
        $targets = array_filter(array_map(fn ($url) => $this->allowedTarget((string) $url), $urls));
        if (empty($targets)) {
            return $images;
        }

        $responses = Http::pool(function (Pool $pool) use ($targets, $urls, $maxBytes, $timeout) {
            foreach ($targets as $key => $target) {
                $this->prepare($pool->as((string) $key), $target, $maxBytes, $timeout)->get((string) $urls[$key]);
            }
        });

        foreach (array_keys($targets) as $key) {
            $response = $responses[(string) $key] ?? null;
            if (!$response instanceof Response) {
                continue;
            }
            try {
                if ($response->redirect()) {
                    $next = $this->redirectTarget((string) $urls[$key], $response);
                    $images[$key] = $next === null ? null : $this->fetch($next, $maxBytes, $timeout);
                } else {
                    $images[$key] = $this->imageFrom($response, $maxBytes);
                }
            } catch (\Throwable $e) {
                // One picture that cannot be loaded must not stop the others.
            }
        }

        return $images;
    }

    /** @param array{host: string, port: int, ip: string} $target */
    private function prepare(PendingRequest $request, array $target, int $maxBytes, int $timeout): PendingRequest
    {
        return $request->withOptions([
            // Every redirect target must pass the same check, so redirects are followed by hand.
            'allow_redirects' => false,
            'curl' => [
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_MAXFILESIZE => $maxBytes,
                // Connect to the address that was checked, not to a second DNS answer.
                CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"],
            ],
        ])->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            'Accept' => 'image/webp,image/jpeg,image/png,image/*;q=0.8',
        ])->timeout($timeout);
    }

    private function redirectTarget(string $url, Response $response): ?string
    {
        $location = $response->header('Location');
        if ($location === '') {
            return null;
        }

        return (string) \GuzzleHttp\Psr7\UriResolver::resolve(
            new \GuzzleHttp\Psr7\Uri($url),
            new \GuzzleHttp\Psr7\Uri($location)
        );
    }

    /** @return array{bytes: string, mime: string}|null */
    private function imageFrom(Response $response, int $maxBytes): ?array
    {
        $bytes = $response->successful() ? $response->body() : '';
        if ($bytes === '' || strlen($bytes) > $maxBytes || !self::fitsPixelLimit($bytes)) {
            return null;
        }

        return ['bytes' => $bytes, 'mime' => getimagesizefromstring($bytes)['mime']];
    }

    /** @return array{host: string, port: int, ip: string}|null */
    private function allowedTarget(string $url): ?array
    {
        if (preg_match('/[\s\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (!in_array($scheme, ['http', 'https'], true) || !in_array($port, [80, 443], true)
            || isset($parts['user']) || isset($parts['pass'])
            || !preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host)) {
            return null;
        }
        // Odd spellings of an address (127.1, 0x7f.1, 2130706433) are never real image hosts.
        if (preg_match('/(^|\.)(\d+|0x[0-9a-f]*)$/', $host) && !filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        $ips = $this->resolve($host);
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }

        return $ips ? ['host' => $host, 'port' => $port, 'ip' => $ips[0]] : null;
    }

    /** @return string[] IPv4 addresses of the host. */
    protected function resolve(string $host): array
    {
        return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    }

    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        // Not covered by the PHP flags: carrier NAT, protocol, benchmark and multicast ranges.
        return !\Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, ['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '224.0.0.0/4']);
    }
}
