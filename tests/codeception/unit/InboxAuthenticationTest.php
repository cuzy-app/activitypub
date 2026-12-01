<?php

namespace tests\codeception\unit\modules\activitypub;

use humhub\modules\activitypub\jobs\ProcessInboxActivity;
use humhub\modules\activitypub\services\KeyManager;
use humhub\modules\activitypub\services\RemoteActorResolver;
use humhub\modules\activitypub\services\SignatureService;
use RuntimeException;
use tests\codeception\_support\HumHubDbTestCase;

/**
 * Inbox HTTP Signature authentication (ProcessInboxActivity::authenticate()) with the remote
 * fetches mocked: the key must belong to the activity's actor, whatever the keyId layout.
 */
class InboxAuthenticationTest extends HumHubDbTestCase
{
    private const PATH = '/activitypub/inbox';
    private const HOST = 'humhub.local';

    /** @var array<string,array{0:string,1:string}> name => [privatePem, publicPem] */
    private static array $keys = [];

    private function key(string $name): array
    {
        return self::$keys[$name] ??= (new KeyManager())->generateKeypair();
    }

    /** A resolver whose fetches are served from $docs (url => document); records fetched URLs. */
    private function resolver(array $docs): RemoteActorResolver
    {
        return new class ($docs) extends RemoteActorResolver {
            public array $fetched = [];

            public function __construct(public array $docs)
            {
            }

            protected function fetchDocument(string $url): array
            {
                $this->fetched[] = $url;
                if (!isset($this->docs[$url])) {
                    throw new RuntimeException('404 ' . $url);
                }
                return $this->docs[$url];
            }
        };
    }

    private function actorDoc(string $id, $publicKey): array
    {
        return ['id' => $id, 'type' => 'Person', 'inbox' => $id . '/inbox', 'publicKey' => $publicKey];
    }

    /**
     * Run authenticate() on an activity by $actorUrl signed with $privatePem under $keyId.
     *
     * @param array<string,string> $extraParams extra Signature parameters (created, expires)
     */
    private function authenticate(RemoteActorResolver $resolver, string $actorUrl, string $keyId, string $privatePem, array $headerList = ['(request-target)', 'host', 'date', 'digest'], array $extraParams = [], ?string $date = null): ?array
    {
        $body = json_encode(['id' => $actorUrl . '/activities/1', 'type' => 'Follow', 'actor' => $actorUrl, 'object' => 'https://' . self::HOST . '/u/x']);
        $headers = [
            'host' => self::HOST,
            'date' => $date ?? gmdate('D, d M Y H:i:s') . ' GMT',
            'digest' => SignatureService::digest($body),
            'content-type' => 'application/activity+json',
        ];
        $svc = new SignatureService();
        $signing = $headers;
        foreach ($extraParams as $name => $value) {
            $signing['(' . $name . ')'] = $value;
        }
        $signature = $svc->signString($svc->buildSigningString('POST', self::PATH, $signing, $headerList), $privatePem);
        $params = 'keyId="' . $keyId . '",algorithm="hs2019",headers="' . implode(' ', $headerList) . '"';
        foreach ($extraParams as $name => $value) {
            $params .= ',' . $name . '=' . $value;
        }
        $headers['signature'] = $params . ',signature="' . $signature . '"';

        $job = new class ([
            'rawBody' => $body,
            'headers' => $headers,
            'requestPath' => self::PATH,
            'canonicalPath' => self::PATH,
        ]) extends ProcessInboxActivity {
            public ?RemoteActorResolver $resolverStub = null;

            protected function createActorResolver(): RemoteActorResolver
            {
                return $this->resolverStub;
            }
        };
        $job->resolverStub = $resolver;

        $method = new \ReflectionMethod(ProcessInboxActivity::class, 'authenticate');
        $method->setAccessible(true);
        return $method->invoke($job, $actorUrl);
    }

    public function testMastodonKeyIdFragmentOnActor()
    {
        [$priv, $pub] = $this->key('alice');
        $actor = 'https://mastodon.example/users/alice';
        $resolver = $this->resolver([
            $actor => $this->actorDoc($actor, ['id' => $actor . '#main-key', 'owner' => $actor, 'publicKeyPem' => $pub]),
        ]);
        $doc = $this->authenticate($resolver, $actor, $actor . '#main-key', $priv);
        $this->assertSame($actor, $doc['id'] ?? null);
        $this->assertSame([$actor], $resolver->fetched);
    }

    public function testGoToSocialKeyIdOnSeparatePath()
    {
        [$priv, $pub] = $this->key('alice');
        $actor = 'https://gts.example/users/alice';
        $keyId = $actor . '/main-key';
        $resolver = $this->resolver([
            $actor => $this->actorDoc($actor, ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => $pub]),
        ]);
        $this->assertSame($actor, $this->authenticate($resolver, $actor, $keyId, $priv)['id'] ?? null);
    }

    public function testKeyReferencedByUriIsFetchedFromKeyId()
    {
        [$priv, $pub] = $this->key('alice');
        $actor = 'https://gts.example/users/alice';
        $keyId = $actor . '/main-key';
        $keyDoc = $this->actorDoc($actor, ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => $pub]);
        // The actor references its key by URI only, or by an entry without PEM.
        foreach ([$keyId, ['id' => $keyId, 'owner' => $actor]] as $reference) {
            $resolver = $this->resolver([$actor => $this->actorDoc($actor, $reference), $keyId => $keyDoc]);
            $this->assertSame($actor, $this->authenticate($resolver, $actor, $keyId, $priv)['id'] ?? null);
            $this->assertSame([$actor, $keyId], $resolver->fetched);
        }
    }

    public function testUnreferencedKeyFileOwnedByActorIsRejected()
    {
        [, $alicePub] = $this->key('alice');
        [$malloryPriv, $malloryPub] = $this->key('mallory');
        $actor = 'https://misskey.example/users/alice';
        // Mallory uploaded a key file to the same host claiming alice as owner.
        $keyId = 'https://misskey.example/files/abc#k';
        $keyFile = ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => $malloryPub];
        foreach ([null, ['id' => $actor . '#main-key', 'owner' => $actor, 'publicKeyPem' => $alicePub]] as $publicKey) {
            $resolver = $this->resolver([
                $actor => $this->actorDoc($actor, $publicKey),
                'https://misskey.example/files/abc' => $keyFile,
            ]);
            $this->assertNull($this->authenticate($resolver, $actor, $keyId, $malloryPriv));
            $this->assertSame([$actor], $resolver->fetched);
        }
    }

    public function testKeyReferencedByUriOnAnotherHostIsRejected()
    {
        [$evilPriv, $evilPub] = $this->key('mallory');
        $actor = 'https://mastodon.example/users/alice';
        $keyId = 'https://evil.example/key#k';
        $resolver = $this->resolver([
            $actor => $this->actorDoc($actor, $keyId),
            'https://evil.example/key' => ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => $evilPub],
        ]);
        $this->assertNull($this->authenticate($resolver, $actor, $keyId, $evilPriv));
        $this->assertSame([$actor], $resolver->fetched);
    }

    public function testBookWyrmKeyIdWithTrailingSlash()
    {
        [$priv, $pub] = $this->key('alice');
        $actor = 'https://bw.example/user/alice';
        $keyId = $actor . '/#main-key';
        $resolver = $this->resolver([
            $actor => $this->actorDoc($actor, ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => $pub]),
        ]);
        $this->assertSame($actor, $this->authenticate($resolver, $actor, $keyId, $priv)['id'] ?? null);
    }

    public function testPublicKeyArray()
    {
        [$priv, $pub] = $this->key('alice');
        [, $otherPub] = $this->key('other');
        $actor = 'https://misc.example/users/alice';
        $resolver = $this->resolver([
            $actor => $this->actorDoc($actor, [
                ['id' => $actor . '#ed25519-key', 'owner' => $actor, 'publicKeyPem' => $otherPub],
                ['id' => $actor . '#main-key', 'owner' => $actor, 'publicKeyPem' => $pub],
            ]),
        ]);
        $this->assertSame($actor, $this->authenticate($resolver, $actor, $actor . '#main-key', $priv)['id'] ?? null);
    }

    public function testKeyIdOnAnotherHostIsRejectedWithoutFetchingIt()
    {
        [$victimPriv, $victimPub] = $this->key('alice');
        [$evilPriv, $evilPub] = $this->key('mallory');
        $victim = 'https://mastodon.example/users/alice';
        $evilKey = 'https://evil.example/actor#main-key';
        $resolver = $this->resolver([
            $victim => $this->actorDoc($victim, ['id' => $victim . '#main-key', 'owner' => $victim, 'publicKeyPem' => $victimPub]),
            // The attacker's document claims the victim as id and owner of its own key.
            'https://evil.example/actor' => $this->actorDoc($victim, ['id' => $evilKey, 'owner' => $victim, 'publicKeyPem' => $evilPub]),
        ]);
        $this->assertNull($this->authenticate($resolver, $victim, $evilKey, $evilPriv));
        $this->assertSame([$victim], $resolver->fetched);
    }

    public function testKeyOfAnotherActorOnSameHostIsRejected()
    {
        [, $alicePub] = $this->key('alice');
        [$malloryPriv, $malloryPub] = $this->key('mallory');
        $alice = 'https://mastodon.example/users/alice';
        $mallory = 'https://mastodon.example/users/mallory';
        $resolver = $this->resolver([
            $alice => $this->actorDoc($alice, ['id' => $alice . '#main-key', 'owner' => $alice, 'publicKeyPem' => $alicePub]),
            $mallory => $this->actorDoc($mallory, ['id' => $mallory . '#main-key', 'owner' => $mallory, 'publicKeyPem' => $malloryPub]),
        ]);
        $this->assertNull($this->authenticate($resolver, $alice, $mallory . '#main-key', $malloryPriv));
        // Same with a key listed in the actor's own document but owned by someone else.
        $resolver = $this->resolver([
            $alice => $this->actorDoc($alice, ['id' => $alice . '#main-key', 'owner' => $mallory, 'publicKeyPem' => $malloryPub]),
        ]);
        $this->assertNull($this->authenticate($resolver, $alice, $alice . '#main-key', $malloryPriv));
    }

    public function testActorDocumentNotServedFromItsIdIsRejected()
    {
        [$evilPriv, $evilPub] = $this->key('mallory');
        $victim = 'https://mastodon.example/users/alice';
        $evilActor = 'https://evil.example/users/alice';
        // The activity names the attacker's URL as actor, whose document claims the victim's id.
        $resolver = $this->resolver([
            $evilActor => $this->actorDoc($victim, ['id' => $evilActor . '#main-key', 'owner' => $victim, 'publicKeyPem' => $evilPub]),
        ]);
        $this->assertNull($this->authenticate($resolver, $evilActor, $evilActor . '#main-key', $evilPriv));
    }

    public function testSignatureByAnotherKeyIsRejected()
    {
        [, $pub] = $this->key('alice');
        [$otherPriv] = $this->key('other');
        $actor = 'https://mastodon.example/users/alice';
        $resolver = $this->resolver([
            $actor => $this->actorDoc($actor, ['id' => $actor . '#main-key', 'owner' => $actor, 'publicKeyPem' => $pub]),
        ]);
        $this->assertNull($this->authenticate($resolver, $actor, $actor . '#main-key', $otherPriv));
    }

    public function testCreatedInsteadOfDateAndRequiredHeaders()
    {
        [$priv, $pub] = $this->key('alice');
        $actor = 'https://hubzilla.example/channel/alice';
        $keyId = $actor . '#main-key';
        $docs = [$actor => $this->actorDoc($actor, ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => $pub])];

        $withCreated = ['(request-target)', '(created)', 'host', 'digest'];
        $this->assertNotNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, $withCreated, ['created' => (string) time()]));
        $this->assertNotNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, ['(request-target)', '(created)', '(expires)', 'host', 'digest'], ['created' => (string) time(), 'expires' => (string) (time() + 300)]));

        // Stale (created), expired (expires), stale date.
        $this->assertNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, $withCreated, ['created' => (string) (time() - 7200)]));
        $this->assertNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, ['(request-target)', '(created)', '(expires)', 'host', 'digest'], ['created' => (string) time(), 'expires' => (string) (time() - 10)]));
        $this->assertNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, ['(request-target)', 'host', 'date', 'digest'], [], gmdate('D, d M Y H:i:s', time() - 7200) . ' GMT'));

        // Neither date nor (created); host, digest or (request-target) not signed.
        $this->assertNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, ['(request-target)', 'host', 'digest']));
        $this->assertNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, ['(request-target)', 'date', 'digest']));
        $this->assertNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, ['(request-target)', 'host', 'date']));
        $this->assertNull($this->authenticate($this->resolver($docs), $actor, $keyId, $priv, ['host', 'date', 'digest']));
    }

    public function testUserEnteredProfileUrlIsRefetchedFromItsId()
    {
        $actor = 'https://mastodon.example/users/alice';
        $profileUrl = 'https://mastodon.example/@alice';
        $resolver = $this->resolver([
            $profileUrl => $this->actorDoc($actor, null),
            $actor => $this->actorDoc($actor, null) + ['name' => 'canonical'],
        ]);
        $doc = $resolver->fetchUserEnteredDocument($profileUrl);
        $this->assertSame('canonical', $doc['name'] ?? null);
        $this->assertSame([$profileUrl, $actor], $resolver->fetched);

        // The strict fetch still refuses the profile URL.
        $this->expectException(RuntimeException::class);
        $resolver->fetchActorDocument($profileUrl);
    }

    public function testUserEnteredUrlWhoseIdIsNotServedFromItselfIsRejected()
    {
        $resolver = $this->resolver([
            'https://evil.example/@alice' => $this->actorDoc('https://mastodon.example/users/alice', null),
            // The claimed id serves a document with yet another id.
            'https://mastodon.example/users/alice' => $this->actorDoc('https://mastodon.example/users/bob', null),
        ]);
        $this->expectException(RuntimeException::class);
        $resolver->fetchUserEnteredDocument('https://evil.example/@alice');
    }
}
