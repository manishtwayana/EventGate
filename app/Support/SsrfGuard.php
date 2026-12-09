<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Blocks destination URLs that point at private, loopback, link-local or
 * otherwise reserved addresses, so users cannot make the gateway call
 * internal services.
 *
 * Limitation: DNS is resolved here and again by the HTTP client, so a hostile
 * DNS server could still answer differently the second time (DNS rebinding).
 * For stricter protection, pin the resolved IP with cURL's CURLOPT_RESOLVE.
 */
class SsrfGuard
{
    public static function assertSafe(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Destination URL must be a valid http(s) URL');
        }

        // Self-hosted installs can opt in to private destinations (see config/gateway.php)
        if (config('gateway.allow_private_destinations')) {
            return;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP)
            ? [$host]
            : (gethostbynamel($host) ?: []);

        if ($ips === []) {
            throw new InvalidArgumentException("Destination host does not resolve: {$host}");
        }

        foreach ($ips as $ip) {
            $isPublic = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );

            if ($isPublic === false) {
                throw new InvalidArgumentException('Destination resolves to a blocked (private or reserved) address');
            }
        }
    }
}
