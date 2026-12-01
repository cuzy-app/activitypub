<?php

namespace tests\codeception\unit\modules\activitypub;

use humhub\modules\activitypub\services\UrlSafety;
use tests\codeception\_support\HumHubDbTestCase;

class UrlSafetyTest extends HumHubDbTestCase
{
    public function testRejectsNonHttpsAndMalformed()
    {
        $this->assertFalse(UrlSafety::isSafePublicUrl('not a url'));
        $this->assertFalse(UrlSafety::isSafePublicUrl('http://example.com/actor')); // not https
        $this->assertFalse(UrlSafety::isSafePublicUrl('ftp://example.com'));
    }

    public function testRejectsPrivateAndLoopbackLiterals()
    {
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://127.0.0.1/x'));
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://10.0.0.5/x'));
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://192.168.1.10/x'));
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://169.254.169.254/x')); // link-local metadata
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://[::1]/x'));
    }

    public function testAllowsPublicHttps()
    {
        $this->assertTrue(UrlSafety::isSafePublicUrl('https://mastodon.social/users/alice'));
    }

    public function testRejectsParserDifferentialAndCredentialUrls()
    {
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://example.com\\@127.0.0.1/x'));
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://user@example.com/x'));
        $this->assertFalse(UrlSafety::isSafePublicUrl("https://example.com/x\ny"));
    }

    public function testRejectsRangesMissedByPhpFlags()
    {
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://100.64.0.1/x')); // carrier-grade NAT
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://[64:ff9b::7f00:1]/x')); // NAT64 → 127.0.0.1
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://[2002:7f00:1::]/x')); // 6to4 → 127.0.0.1
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://[64:ff9b::a00:5]/x')); // NAT64 → 10.0.0.5
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://[64:ff9b::6440:1]/x')); // NAT64 → 100.64.0.1
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://[2002:c0a8:10a::]/x')); // 6to4 → 192.168.1.10
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://[64:ff9b:1::5db8:d822]/x')); // local-use NAT64, not checkable
    }

    public function testAllowsNat64And6to4OfPublicIpv4()
    {
        // DNS64 on IPv6-only hosts synthesizes 64:ff9b::/96 addresses for IPv4-only servers.
        $this->assertTrue(UrlSafety::isSafePublicUrl('https://[64:ff9b::5db8:d822]/x')); // → 93.184.216.34
        $this->assertTrue(UrlSafety::isSafePublicUrl('https://[2002:5db8:d822::1]/x')); // 6to4 → 93.184.216.34
    }

    public function testHttpUrlOrNull()
    {
        $this->assertSame('https://example.com/a?b=1', UrlSafety::httpUrlOrNull('https://example.com/a?b=1'));
        $this->assertNull(UrlSafety::httpUrlOrNull('javascript:alert(1)'));
        $this->assertNull(UrlSafety::httpUrlOrNull('data:text/html,x'));
        $this->assertNull(UrlSafety::httpUrlOrNull('https://example.com/"onmouseover="x'));
        $this->assertNull(UrlSafety::httpUrlOrNull(['https://example.com']));
    }
}
