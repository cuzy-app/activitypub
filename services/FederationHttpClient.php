<?php

namespace humhub\modules\activitypub\services;

use humhub\libs\HttpClient;
use RuntimeException;

/**
 * HttpClient hardened for federation traffic: no redirect following (prevents
 * SSRF-via-redirect), HTTPS-only, enforced timeouts. These options are applied
 * AFTER humhub\libs\HttpClient::beforeSend() (which REPLACES request options
 * with CURLHelper defaults), so they survive.
 */
class FederationHttpClient extends HttpClient
{
    public function beforeSend($request)
    {
        parent::beforeSend($request);

        // Pin the connection to the IPs that passed the SSRF check, so a second DNS
        // lookup by cURL (DNS rebinding) cannot reach a private address.
        $parts = parse_url((string) $request->getFullUrl());
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $ips = UrlSafety::publicIps((string) $request->getFullUrl());
            if ($ips === null) {
                throw new RuntimeException('Refusing to connect to unsafe URL: ' . $request->getFullUrl());
            }
            $request->addOptions([
                CURLOPT_RESOLVE => [$host . ':' . ($parts['port'] ?? 443) . ':' . implode(',', array_map(
                    static fn(string $ip) => str_contains($ip, ':') ? '[' . $ip . ']' : $ip,
                    $ips
                ))],
            ]);
        }

        $request->addOptions([
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
    }
}
