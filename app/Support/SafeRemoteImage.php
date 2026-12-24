<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * Downloads an image from a visitor-supplied URL without letting that URL reach
 * this server's own or internal network (SSRF).
 */
class SafeRemoteImage
{
    private const MAX_REDIRECTS = 3;

    /**
     * @return array{bytes: string, mime: string}|null Null when the URL is not allowed or is not an image.
     */
    public function fetch(string $url, int $maxBytes = 5 * 1024 * 1024): ?array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->allowedTarget($url);
            if ($target === null) {
                return null;
            }

            $response = Http::withOptions([
                // Every redirect target must pass the same check, so follow them here.
                'allow_redirects' => false,
                'progress' => function ($total, $downloaded) use ($maxBytes) {
                    if ($downloaded > $maxBytes) {
                        throw new \RuntimeException('Remote image is too large.');
                    }
                },
                'curl' => [
                    CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                    // Connect to the address that was checked, not to a second DNS answer.
                    CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"],
                ],
            ])->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                'Accept' => 'image/webp,image/jpeg,image/png,image/*;q=0.8',
            ])->timeout(8)->get($url);

            if ($response->redirect()) {
                $location = $response->header('Location');
                if ($location === '') {
                    return null;
                }
                $url = (string) \GuzzleHttp\Psr7\UriResolver::resolve(
                    new \GuzzleHttp\Psr7\Uri($url),
                    new \GuzzleHttp\Psr7\Uri($location)
                );
                continue;
            }

            $bytes = $response->successful() ? $response->body() : '';
            if ($bytes === '' || strlen($bytes) > $maxBytes) {
                return null;
            }
            $info = @getimagesizefromstring($bytes);

            return $info ? ['bytes' => $bytes, 'mime' => $info['mime']] : null;
        }

        return null;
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
