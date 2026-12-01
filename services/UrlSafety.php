<?php

namespace humhub\modules\activitypub\services;

/**
 * Guards outbound fetches against SSRF: only public, https hosts that do not
 * resolve to private/loopback/link-local/reserved IP ranges are allowed. Domains of
 * the administrator's blocklist are refused too, so nothing is fetched from or
 * delivered to them (this is the single gate of every outbound request).
 */
class UrlSafety
{
    public static function isSafePublicUrl(string $url): bool
    {
        return self::publicIps($url) !== null;
    }

    /**
     * The resolved public IPs of the URL's host, or null when the URL is not a safe
     * public https URL or its domain is blocked (see DomainBlocklist). Callers that connect to the host should pin these IPs
     * (see FederationHttpClient) so a second DNS lookup cannot return another address.
     *
     * @return string[]|null
     */
    public static function publicIps(string $url): ?array
    {
        // Reject what URL parsers disagree about (backslash, whitespace, control characters),
        // so the host validated here is the host the HTTP client connects to.
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = trim($parts['host'], '[]'); // strip brackets from IPv6 literal

        if (DomainBlocklist::isBlockedHost($host)) {
            return null; // before any DNS lookup
        }

        $ips = self::resolve($host);
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }
        return $ips;
    }

    /** The URL if it is an absolute http(s) URL (safe to use as a link target), else null. */
    public static function httpUrlOrNull(mixed $url): ?string
    {
        if (!is_string($url) || !preg_match('#^https?://[^\s<>"\'\\\\]+$#i', $url)) {
            return null;
        }
        return $url;
    }

    /** @return string[] resolved IPs (or the literal IP if host is already an IP) */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $r) {
                if (!empty($r['ip'])) {
                    $ips[] = $r['ip'];
                }
                if (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        return $ips;
    }

    private static function isPublicIp(string $ip): bool
    {
        if (filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false) {
            return false;
        }
        // Ranges PHP's flags let through: carrier-grade NAT, IETF protocol assignments,
        // benchmarking, and IPv6 transition prefixes that embed an IPv4 address.
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        // NAT64 (64:ff9b::/96, used by DNS64 on IPv6-only hosts) and 6to4 (2002::/16): the
        // embedded IPv4 address decides.
        if (self::inCidr($packed, '64:ff9b::/96')) {
            return self::isPublicIp((string) inet_ntop(substr($packed, 12, 4)));
        }
        if (self::inCidr($packed, '2002::/16')) {
            return self::isPublicIp((string) inet_ntop(substr($packed, 2, 4)));
        }
        // Local-use NAT64 (RFC 8215): where the IPv4 address sits depends on the operator's
        // prefix length, so it cannot be checked.
        foreach (['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '64:ff9b:1::/48'] as $cidr) {
            if (self::inCidr($packed, $cidr)) {
                return false;
            }
        }
        return true;
    }

    private static function inCidr(string $packedIp, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $packedNet = inet_pton($net);
        if ($packedNet === false || strlen($packedNet) !== strlen($packedIp)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($packedIp, 0, $bytes) !== substr($packedNet, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($packedIp[$bytes]) & $mask) === (ord($packedNet[$bytes]) & $mask);
    }
}
