<?php

namespace tests\codeception\unit\modules\activitypub;

use humhub\modules\activitypub\models\ConfigureForm;
use humhub\modules\activitypub\services\DomainBlocklist;
use humhub\modules\activitypub\services\UrlSafety;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

class DomainBlocklistTest extends HumHubDbTestCase
{
    private function block(string $text): void
    {
        Yii::$app->getModule('activitypub')->settings->set('blockedDomains', $text);
    }

    public function testNormalizeDomain()
    {
        $this->assertSame('example.com', DomainBlocklist::normalizeDomain(' Example.COM. '));
        $this->assertSame('example.com', DomainBlocklist::normalizeDomain('*.example.com'));
        $this->assertSame('example.com', DomainBlocklist::normalizeDomain('.example.com'));
        $this->assertNull(DomainBlocklist::normalizeDomain('https://example.com/'));
        $this->assertNull(DomainBlocklist::normalizeDomain('exa mple.com'));
        $this->assertNull(DomainBlocklist::normalizeDomain('example.com:8443'));
        $this->assertNull(DomainBlocklist::normalizeDomain(''));
        if (function_exists('idn_to_ascii')) {
            $this->assertSame('xn--bcher-kva.example', DomainBlocklist::normalizeDomain('Bücher.example'));
        }
    }

    public function testParse()
    {
        [$domains, $invalid] = DomainBlocklist::parse("Bad.example\r\n\r\n  bad.example \nhttp://x.example/path\n*.other.example\n");
        $this->assertSame(['bad.example', 'other.example'], $domains);
        $this->assertSame(['http://x.example/path'], $invalid);
    }

    public function testBlockedHostsIncludeSubdomains()
    {
        $this->block("bad.example\nsub.other.example");
        $this->assertTrue(DomainBlocklist::isBlockedHost('bad.example'));
        $this->assertTrue(DomainBlocklist::isBlockedHost('BAD.example'));
        $this->assertTrue(DomainBlocklist::isBlockedHost('social.bad.example'));
        $this->assertTrue(DomainBlocklist::isBlockedHost('a.b.bad.example'));
        $this->assertTrue(DomainBlocklist::isBlockedHost('sub.other.example'));
        $this->assertFalse(DomainBlocklist::isBlockedHost('notbad.example'));
        $this->assertFalse(DomainBlocklist::isBlockedHost('example'));
        $this->assertFalse(DomainBlocklist::isBlockedHost('other.example'));

        $this->assertTrue(DomainBlocklist::isBlockedUrl('https://social.bad.example/users/x#main-key'));
        $this->assertFalse(DomainBlocklist::isBlockedUrl('https://good.example/users/x'));
        $this->assertFalse(DomainBlocklist::isBlockedUrl(null));
        $this->assertFalse(DomainBlocklist::isBlockedUrl('not a url'));
    }

    public function testNothingBlockedByDefaultAndSettingChangeIsPickedUp()
    {
        $this->block('');
        $this->assertFalse(DomainBlocklist::isBlockedHost('bad.example'));
        $this->block('bad.example');
        $this->assertTrue(DomainBlocklist::isBlockedHost('bad.example'));
        $this->block('');
        $this->assertFalse(DomainBlocklist::isBlockedHost('bad.example'));
    }

    public function testBlockedDomainIsNeverFetchedNorDeliveredTo()
    {
        $this->block('bad.example');
        // Refused before any DNS lookup (so no network is needed here)
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://bad.example/inbox'));
        $this->assertFalse(UrlSafety::isSafePublicUrl('https://social.bad.example/users/x'));
        $this->assertNull(UrlSafety::publicIps('https://bad.example/.well-known/webfinger'));
    }

    public function testConfigureFormSavesNormalizedDomainsAndRejectsInvalidLines()
    {
        $form = new ConfigureForm();
        $form->blockedDomains = "Bad.example\n*.other.example\nbad.example";
        $this->assertTrue($form->save());
        $this->assertSame("bad.example\nother.example", DomainBlocklist::getText());
        $this->assertSame("bad.example\nother.example", (new ConfigureForm())->loadSettings()->blockedDomains);

        $form = new ConfigureForm();
        $form->blockedDomains = "good.example\nhttps://bad.example/";
        $this->assertFalse($form->save());
        $this->assertTrue($form->hasErrors('blockedDomains'));
        $this->assertSame("bad.example\nother.example", DomainBlocklist::getText()); // unchanged
    }
}
