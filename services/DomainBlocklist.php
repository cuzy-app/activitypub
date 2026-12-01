<?php

namespace humhub\modules\activitypub\services;

use Yii;

/**
 * Remote domains blocked by the administrator (module setting `blockedDomains`, one domain per
 * line). A domain blocks its subdomains too. Blocked hosts are refused by {@see UrlSafety}, the
 * single gate of every outbound fetch and delivery, and their activities are rejected by the
 * inbox. Domains are stored lowercase, in punycode, without a trailing dot.
 */
class DomainBlocklist
{
    /** @var array{0: string, 1: array<string, true>}|null the raw setting value and its parsed set */
    private static ?array $cache = null;

    /** The normalized domain (lowercase, punycode, no `*.`/`.` prefix, no trailing dot), or null when it is not a valid domain name. */
    public static function normalizeDomain(string $domain): ?string
    {
        $domain = strtolower(trim($domain));
        $domain = rtrim(preg_replace('/^(\*\.|\.)/', '', $domain), '.');
        if ($domain === '' || preg_match('/[\x00-\x20\x7f\/\\\\@:?#]/', $domain)) {
            return null;
        }
        if (!preg_match('/^[\x20-\x7e]*$/', $domain)) { // non-ASCII: IDN
            if (!function_exists('idn_to_ascii')) {
                return null;
            }
            $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if (!is_string($ascii)) {
                return null;
            }
            $domain = strtolower($ascii);
        }
        return preg_match('/^[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?)*$/', $domain) ? $domain : null;
    }

    /**
     * Parse the textarea content: one domain per line.
     *
     * @return array{0: string[], 1: string[]} the normalized, unique valid domains and the invalid lines
     */
    public static function parse(string $text): array
    {
        $domains = [];
        $invalid = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $domain = self::normalizeDomain($line);
            if ($domain === null) {
                $invalid[] = $line;
            } else {
                $domains[$domain] = $domain;
            }
        }
        return [array_values($domains), $invalid];
    }

    /** The domains blocked, as saved (normalized, one per line). */
    public static function getText(): string
    {
        return (string) Yii::$app->getModule('activitypub')->settings->get('blockedDomains', '');
    }

    /** Whether the host is a blocked domain or one of its subdomains. */
    public static function isBlockedHost(string $host): bool
    {
        $text = self::getText();
        if ($text === '') {
            return false;
        }
        if (self::$cache === null || self::$cache[0] !== $text) {
            self::$cache = [$text, array_fill_keys(self::parse($text)[0], true)]; // re-parsed only when the setting changes
        }

        $host = self::normalizeDomain(trim($host, '[]'));
        if ($host === null) {
            return false;
        }
        // The host, then its parent domains: a.b.example.com, b.example.com, example.com, com
        while (true) {
            if (isset(self::$cache[1][$host])) {
                return true;
            }
            $dot = strpos($host, '.');
            if ($dot === false) {
                return false;
            }
            $host = substr($host, $dot + 1);
        }
    }

    /** Whether the URL (or the `scheme://host/...` of an actor id) points to a blocked domain. */
    public static function isBlockedUrl(?string $url): bool
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
        return is_string($host) && $host !== '' && self::isBlockedHost($host);
    }
}
