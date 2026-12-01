<?php

namespace humhub\modules\activitypub\jobs;

use humhub\modules\comment\models\Comment;
use humhub\modules\content\models\Content;
use humhub\modules\content\services\ContentTagService;
use humhub\modules\activitypub\models\FederationFollow;
use humhub\modules\activitypub\models\FederationObject;
use humhub\modules\activitypub\models\SpaceCommunity;
use humhub\modules\activitypub\models\LocalActor;
use humhub\modules\activitypub\models\RemoteActor;
use humhub\modules\post\models\Post;
use humhub\modules\topic\models\Topic;
use humhub\modules\activitypub\services\ActivityLog;
use humhub\modules\activitypub\services\DomainBlocklist;
use humhub\modules\activitypub\services\FederatedHtml;
use humhub\modules\activitypub\services\FederationUrl;
use humhub\modules\activitypub\services\InboundInteractionService;
use humhub\modules\activitypub\services\LocalObjectResolver;
use humhub\modules\activitypub\services\RemoteActorResolver;
use humhub\modules\activitypub\services\RemoteObjectResolver;
use humhub\modules\activitypub\services\SignatureService;
use humhub\modules\queue\ActiveJob;
use humhub\modules\user\models\Profile;
use humhub\modules\user\models\User;
use Yii;

/**
 * Authenticates an inbound activity's HTTP Signature (digest required, fresh
 * date or (created), key taken from the activity actor's own document) and ONLY THEN
 * resolves/persists the remote actor and dispatches by type. Phase 3 handles
 * Follow and Undo{Follow}; other types are logged and ignored.
 */
class ProcessInboxActivity extends ActiveJob
{
    public string $rawBody = '';
    public array $headers = [];
    public string $requestPath = '';
    /** The request path as the remote signed it, rebuilt from our base URL (see InboxController). */
    public string $canonicalPath = '';
    public ?string $targetGuid = null;

    public function run()
    {
        $activity = json_decode($this->rawBody, true);
        if (!is_array($activity) || empty($activity['type']) || empty($activity['actor'])) {
            Yii::warning('ActivityPub inbox: malformed activity', 'activitypub');
            return;
        }

        $actorUrl = is_array($activity['actor']) ? ($activity['actor']['id'] ?? '') : (string) $activity['actor'];
        if ($actorUrl === '') {
            return;
        }

        // The domain may have been blocked after the activity was queued: no fetch, no storage.
        if (DomainBlocklist::isBlockedUrl($actorUrl)) {
            ActivityLog::record('in', $activity['type'] ?? null, $actorUrl, $this->rawBody, 'rejected', 'blocked domain');
            return;
        }

        // Authenticate BEFORE any persistence or trust. Returns the verified
        // signer document; the shadow actor is created lazily by the handlers,
        // only when something is actually stored.
        $signerDoc = $this->authenticate($actorUrl);
        if ($signerDoc === null) {
            Yii::warning('ActivityPub inbox: authentication failed for ' . $actorUrl, 'activitypub');
            ActivityLog::record('in', $activity['type'] ?? null, $actorUrl, $this->rawBody, 'rejected', 'signature/verification failed');
            return;
        }
        $signerId = (string) ($signerDoc['id'] ?? $actorUrl);

        switch ($activity['type']) {
            case 'Follow':
                $this->handleFollow($activity, $signerId, $signerDoc);
                break;
            case 'Undo':
                $this->handleUndo($activity, $signerId);
                break;
            case 'Create':
                $this->handleCreate($activity, $signerId, $signerDoc);
                break;
            case 'Like':
                $this->handleLike($activity, $signerId, $signerDoc);
                break;
            case 'Accept':
                $this->handleAccept($activity, $signerId);
                break;
            case 'Delete':
                $this->handleDelete($activity, $signerId);
                break;
            case 'Update':
                $this->handleUpdate($activity, $signerId);
                break;
            default:
                Yii::info('ActivityPub inbox: ignoring unsupported type ' . $activity['type'], 'activitypub');
        }

        ActivityLog::record('in', $activity['type'], $actorUrl, $this->rawBody, 'processed');
    }

    /**
     * Verify the HTTP Signature and, on success, return the verified actor
     * document (NOT persisted — handlers create the shadow actor only when they
     * actually store something). Returns null (caller drops the activity) on any
     * verification failure.
     */
    private function authenticate(string $actorUrl): ?array
    {
        $parsed = SignatureService::parseSignatureHeader($this->headers['signature'] ?? '');
        if (empty($parsed['signature']) || empty($parsed['headers']) || empty($parsed['keyId'])) {
            return null;
        }

        $headerList = array_map('strtolower', explode(' ', $parsed['headers']));

        // The signature must cover the request line, our host and the body digest, and a
        // time (`date`, or the hs2019 `(created)` parameter) for the replay window —
        // otherwise a captured signature could be replayed on another path/host or later.
        foreach (['(request-target)', 'host', 'digest'] as $required) {
            if (!in_array($required, $headerList, true)) {
                Yii::warning('ActivityPub inbox: required header not signed (' . $required . ') [' . $parsed['headers'] . ']', 'activitypub');
                return null;
            }
        }
        if (!in_array('date', $headerList, true) && !in_array('(created)', $headerList, true)) {
            Yii::warning('ActivityPub inbox: neither date nor (created) signed [' . $parsed['headers'] . ']', 'activitypub');
            return null;
        }

        if (!hash_equals(SignatureService::digest($this->rawBody), (string) ($this->headers['digest'] ?? ''))) {
            Yii::warning('ActivityPub inbox: digest mismatch (got ' . (string) ($this->headers['digest'] ?? '') . ')', 'activitypub');
            return null;
        }

        // Reject stale/future-dated requests (basic replay window), for every signed time.
        $headers = $this->headers;
        if (in_array('date', $headerList, true) && !$this->isFreshDate((string) ($headers['date'] ?? ''))) {
            Yii::warning('ActivityPub inbox: stale/invalid date (' . (string) ($headers['date'] ?? '') . ')', 'activitypub');
            return null;
        }
        if (in_array('(created)', $headerList, true)) {
            $created = (string) ($parsed['created'] ?? '');
            if (!ctype_digit($created) || !$this->isFreshTimestamp((int) $created)) {
                Yii::warning('ActivityPub inbox: stale/invalid (created) (' . $created . ')', 'activitypub');
                return null;
            }
            $headers['(created)'] = $created; // signing-string line "(created): <created>"
        }
        if (in_array('(expires)', $headerList, true)) {
            $expires = (string) ($parsed['expires'] ?? '');
            if (!ctype_digit($expires) || (int) $expires < time()) {
                Yii::warning('ActivityPub inbox: expired signature (' . $expires . ')', 'activitypub');
                return null;
            }
            $headers['(expires)'] = $expires;
        }

        // Fetch the activity's actor by its own id (the document must be served from that id,
        // see fetchActorDocument) and take the key from it: the keyId must be one of the
        // actor's keys (or a key on the actor's host owned by the actor). A key published by
        // anyone else is never accepted for this actor. No persistence.
        $keyId = (string) $parsed['keyId'];
        $resolver = $this->createActorResolver();
        try {
            $actorDoc = $resolver->fetchActorDocument($actorUrl);
        } catch (\Throwable $e) {
            Yii::warning('ActivityPub inbox: actor fetch failed: ' . $e->getMessage(), 'activitypub');
            return null;
        }
        $pem = $resolver->actorKeyPem($actorDoc, $keyId);
        if ($pem === null) {
            Yii::warning('ActivityPub inbox: keyId ' . $keyId . ' is not a key of actor ' . $actorUrl, 'activitypub');
            return null;
        }

        $svc = new SignatureService();
        // Reconstruct from ALL received headers so any signed header resolves. A
        // reverse proxy in front of PHP may have rewritten `host` or the path, but the
        // remote signed the public values it addressed — so besides the received
        // values also try the canonical ones derived from our own base URL.
        $receivedHost = (string) ($this->headers['host'] ?? '');
        $canonicalHost = $this->canonicalHost();
        $candidates = $svc->signingStringCandidates(
            'POST',
            [$this->requestPath, $this->canonicalPath],
            [$receivedHost, $canonicalHost],
            $headers,
            $headerList
        );
        $verified = false;
        foreach ($candidates as $signingString) {
            if ($svc->verifyString($signingString, $parsed['signature'], $pem)) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            $missing = SignatureService::missingSignedHeaders($this->headers, $headerList);
            Yii::warning('ActivityPub inbox: signature verify failed (actor ' . $actorUrl
                . ', signed headers [' . $parsed['headers'] . ']'
                . ', received host "' . $receivedHost . '" path "' . $this->requestPath . '"'
                . ', canonical host "' . $canonicalHost . '" path "' . $this->canonicalPath . '"'
                . ($missing !== [] ? ', missing signed headers [' . implode(' ', $missing) . ']' : '')
                . ')', 'activitypub');
            return null;
        }

        return $actorDoc;
    }

    /** The resolver used to fetch the actor and its key (overridden in tests). */
    protected function createActorResolver(): RemoteActorResolver
    {
        return new RemoteActorResolver();
    }

    /** Remote interactions are only accepted on content that is still published and public. */
    private function isPublicContent(?Content $content): bool
    {
        return $content !== null
            && (int) $content->state === Content::STATE_PUBLISHED
            && (int) $content->visibility === Content::VISIBILITY_PUBLIC;
    }

    /** Persist (creating if needed) the signer as a remote actor — call only when about to store. */
    private function persistActor(string $signerId, array $signerDoc): RemoteActor
    {
        return (new RemoteActorResolver())->resolveFromDocument($signerId, $signerDoc);
    }

    /** Our public host as remotes sign it; '' when no base URL is available (e.g. unconfigured console). */
    private function canonicalHost(): string
    {
        try {
            return FederationUrl::domain();
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function isFreshDate(string $date): bool
    {
        if ($date === '') {
            return false;
        }
        $ts = strtotime($date);
        if ($ts === false) {
            return false;
        }
        return $this->isFreshTimestamp($ts);
    }

    private function isFreshTimestamp(int $ts): bool
    {
        $delta = time() - $ts;
        return $delta <= 3600 && $delta >= -300; // up to 1h old, 5min future skew
    }

    private function handleFollow(array $activity, string $signerId, array $signerDoc): void
    {
        $localUser = $this->resolveFollowTarget($activity['object'] ?? null);
        if ($localUser === null) {
            Yii::warning('ActivityPub Follow: unknown target object', 'activitypub');
            return;
        }
        $remote = $this->persistActor($signerId, $signerDoc);

        $follow = FederationFollow::findOne([
            'local_user_id' => $localUser->id,
            'remote_actor_id' => $remote->id,
            'direction' => FederationFollow::DIRECTION_INBOUND,
        ]);
        if ($follow === null) {
            $follow = new FederationFollow();
            $follow->local_user_id = $localUser->id;
            $follow->remote_actor_id = $remote->id;
            $follow->direction = FederationFollow::DIRECTION_INBOUND;
        }
        $follow->state = FederationFollow::STATE_ACCEPTED; // auto-accept (spec §12)
        $follow->activity_ap_id = $activity['id'] ?? null;
        $follow->save();

        $this->sendAccept($localUser, $remote, $activity);
    }

    private function handleUndo(array $activity, string $signerId): void
    {
        $remote = RemoteActor::findOne(['ap_id' => $signerId]);
        if ($remote === null) {
            return; // nothing of theirs to undo
        }
        $inner = $activity['object'] ?? null;
        if (!is_array($inner)) {
            return;
        }
        $type = $inner['type'] ?? '';

        if ($type === 'Follow') {
            $localUser = $this->resolveFollowTarget($inner['object'] ?? null);
            if ($localUser === null) {
                return;
            }
            FederationFollow::deleteAll([
                'local_user_id' => $localUser->id,
                'remote_actor_id' => $remote->id,
                'direction' => FederationFollow::DIRECTION_INBOUND,
            ]);
            return;
        }

        if ($type === 'Like') {
            $record = (new LocalObjectResolver())->resolveLikeable($this->objectId($inner['object'] ?? null));
            $author = User::findOne($remote->user_id);
            if ($record !== null && $author !== null) {
                (new InboundInteractionService())->removeLike($record, $author);
            } else {
                Yii::warning('ActivityPub Undo{Like}: could not resolve likeable/author', 'activitypub');
            }
        }
    }

    /**
     * Inbound Create{Note}:
     *  - no inReplyTo → top-level post by a followed actor (ingest as a Post);
     *  - inReplyTo our content → comment on it;
     *  - inReplyTo an earlier part of the SAME author's ingested thread → comment
     *    on the thread root (a multi-part post / self-reply continuation).
     */
    private function handleCreate(array $activity, string $signerId, array $signerDoc): void
    {
        $object = $activity['object'] ?? null;
        if (!is_array($object) || ($object['type'] ?? '') !== 'Note') {
            return;
        }
        // An object may only be created by the origin that hosts its id (a remote must not
        // claim ids on another server, which would shadow that server's real objects).
        $objectHost = strtolower((string) parse_url((string) ($object['id'] ?? ''), PHP_URL_HOST));
        if ($objectHost === '' || $objectHost !== strtolower((string) parse_url($signerId, PHP_URL_HOST))) {
            Yii::warning('ActivityPub Create: object id is not on the actor\'s host', 'activitypub');
            return;
        }
        $inReplyTo = $object['inReplyTo'] ?? null;
        if (!is_string($inReplyTo) || $inReplyTo === '') {
            // Top-level post: only ingest from an actor a local user already follows;
            // never mint a shadow user for a stranger's post.
            $remote = RemoteActor::findOne(['ap_id' => $signerId]);
            if ($remote !== null) {
                $this->ingestRemotePost($object, $remote);
            }
            return;
        }

        // A reply to our own content → a comment on it (the replier may be anyone).
        $content = (new LocalObjectResolver())->resolveContent($inReplyTo);
        if ($content !== null) {
            if (!$this->isPublicContent($content)) {
                return; // the content is no longer public/federated: accept no remote replies
            }
            $remote = $this->persistActor($signerId, $signerDoc);
            $author = User::findOne($remote->user_id);
            if ($author !== null) {
                (new InboundInteractionService())->addRemoteComment($content, $author, $object);
            }
            return;
        }

        // Otherwise: a continuation of a remote thread we already ingested. Only
        // the original author's own self-replies (= the parts of a multi-part
        // post) are threaded in — not third parties replying into the thread.
        $remote = RemoteActor::findOne(['ap_id' => $signerId]);
        if ($remote === null) {
            return; // unknown actor → nothing of theirs to continue
        }
        $parent = $this->resolveRemoteRecord($inReplyTo);
        if ($parent === null || !$this->isAuthoredBy($parent, $remote)) {
            return; // parent not ours, or a reply by someone other than the thread author
        }
        $root = isset($parent->content) ? $parent->content : null;
        $author = User::findOne($remote->user_id);
        if ($root === null || $author === null) {
            return;
        }
        (new InboundInteractionService())->addRemoteComment($root, $author, $object);
    }

    /** Inbound Delete{Note|Tombstone} → soft-delete the ingested remote post/comment (author only). */
    private function handleDelete(array $activity, string $signerId): void
    {
        $remote = RemoteActor::findOne(['ap_id' => $signerId]);
        if ($remote === null) {
            return; // we have nothing of theirs to delete
        }
        $apId = $this->objectId($activity['object'] ?? null);
        $record = $this->resolveRemoteRecord($apId);
        if ($record === null) {
            return; // not something we ingested
        }
        if (!$this->isAuthoredBy($record, $remote)) {
            Yii::warning('ActivityPub Delete: actor is not the author of the target ' . $apId, 'activitypub');
            return;
        }
        try {
            $record->delete();
        } catch (\Throwable $e) {
            Yii::warning('ActivityPub Delete failed for ' . $apId . ': ' . $e->getMessage(), 'activitypub');
            return;
        }
        FederationObject::deleteAll(['ap_id' => $apId, 'direction' => FederationObject::DIRECTION_REMOTE]);
    }

    /** Inbound Update{Note|Person|…} → update content or refresh remote actor. */
    private function handleUpdate(array $activity, string $signerId): void
    {
        $remote = RemoteActor::findOne(['ap_id' => $signerId]);
        if ($remote === null) {
            return; // unknown actor → nothing to update/refresh
        }
        $object = $activity['object'] ?? null;
        if (!is_array($object)) {
            return;
        }
        $objType = $object['type'] ?? '';
        if (in_array($objType, ['Person', 'Application', 'Service', 'Group', 'Organization'], true)) {
            $this->refreshRemoteActor($object, $remote);
            return;
        }
        if ($objType !== 'Note') {
            return;
        }
        $record = $this->resolveRemoteRecord((string) ($object['id'] ?? ''));
        if ($record === null) {
            return;
        }
        if (!$this->isAuthoredBy($record, $remote)) {
            Yii::warning('ActivityPub Update: actor is not the author of the target', 'activitypub');
            return;
        }
        $record->message = FederatedHtml::toText($object['content'] ?? null);
        try {
            if (!$record->save()) {
                Yii::warning('ActivityPub Update save failed: ' . implode(', ', $record->getErrorSummary(true)), 'activitypub');
            }
        } catch (\Throwable $e) {
            Yii::warning('ActivityPub Update error: ' . $e->getMessage(), 'activitypub');
        }
    }

    /** Inbound Update{Person} → refresh the remote actor's shadow user (name, bio, avatar, banner). */
    private function refreshRemoteActor(array $doc, RemoteActor $remote): void
    {
        // An actor may only update itself.
        if ((string) ($doc['id'] ?? '') !== $remote->ap_id) {
            Yii::warning('ActivityPub Update{Person}: object id does not match the signing actor', 'activitypub');
            return;
        }

        $previousIconUrl = $remote->icon_url;
        $previousBannerUrl = $remote->banner_url;

        if (isset($doc['preferredUsername'])) {
            $remote->preferred_username = RemoteActorResolver::cleanUsername($doc['preferredUsername']);
        }
        if (!empty($doc['publicKey']['publicKeyPem'])) {
            $remote->public_key = (string) $doc['publicKey']['publicKeyPem'];
        }
        if (is_array($doc['icon'] ?? null) && !empty($doc['icon']['url'])) {
            $remote->icon_url = (string) $doc['icon']['url'];
        }
        if (is_array($doc['image'] ?? null) && !empty($doc['image']['url'])) {
            $remote->banner_url = (string) $doc['image']['url'];
        }
        $remote->last_refreshed_at = date('Y-m-d H:i:s');
        $remote->save();

        $user = User::findOne($remote->user_id);
        if ($user === null) {
            return;
        }

        $profile = $user->profile;
        $name = trim((string) ($doc['name'] ?? '')) ?: (string) ($remote->preferred_username ?? '');
        if ($name !== '' && $profile !== null) {
            $profile->firstname = mb_substr($name, 0, 255);
            if (empty($profile->lastname)) {
                // HumHub requires a last name; shadow profiles use the domain (matches createShadowUser).
                $profile->lastname = mb_substr((string) ($remote->domain ?: parse_url((string) $remote->ap_id, PHP_URL_HOST)), 0, 255);
            }
            $summary = FederatedHtml::toText($doc['summary'] ?? null);
            if ($summary !== '') {
                $profile->about = $summary;
            }
            if (!$profile->save()) {
                Yii::warning('ActivityPub Update{Person}: profile save failed: ' . implode(', ', $profile->getErrorSummary(true)), 'activitypub');
            }
        }

        (new RemoteActorResolver())->applyProfileImages($user, $doc, $previousIconUrl, $previousBannerUrl);
    }

    /** Resolve a remote-origin AP object id to the ingested local record (Post or Comment), or null. */
    private function resolveRemoteRecord(string $apId)
    {
        return (new RemoteObjectResolver())->resolveRecord($apId);
    }

    /** True if the verified remote actor is the author of the ingested record. */
    private function isAuthoredBy($record, RemoteActor $remote): bool
    {
        if ($record instanceof Post) {
            return (int) ($record->content->created_by ?? 0) === (int) $remote->user_id;
        }
        if ($record instanceof Comment) {
            return (int) $record->created_by === (int) $remote->user_id;
        }
        return false;
    }

    /** Inbound Like → like the referenced local content. */
    private function handleLike(array $activity, string $signerId, array $signerDoc): void
    {
        $apId = $this->objectId($activity['object'] ?? null);
        $record = (new LocalObjectResolver())->resolveLikeable($apId);
        if ($record === null || !$this->isPublicContent($record->content)) {
            Yii::warning('ActivityPub Like: could not resolve likeable for ' . $apId, 'activitypub');
            return; // don't mint a shadow user for a like we can't attach
        }
        $remote = $this->persistActor($signerId, $signerDoc);
        $author = User::findOne($remote->user_id);
        if ($author !== null) {
            (new InboundInteractionService())->addLike($record, $author, (string) ($activity['id'] ?? ''));
        }
    }

    /**
     * If the signer is a subscribed community, mark our Follow accepted and
     * report handled. Community Group actors have no RemoteActor/shadow user.
     */
    public function acceptCommunityFollow(string $signerId): bool
    {
        $coupling = SpaceCommunity::findOne(['community_ap_id' => $signerId]);
        if ($coupling === null) {
            return false;
        }
        if ($coupling->follow_state !== SpaceCommunity::FOLLOW_STATE_ACCEPTED) {
            $coupling->follow_state = SpaceCommunity::FOLLOW_STATE_ACCEPTED;
            $coupling->save(false);
        }
        return true;
    }

    /** Remote accepted our outbound Follow → mark our pending follow(s) to it accepted. */
    private function handleAccept(array $activity, string $signerId): void
    {
        // A community accepting our Space's Follow — no shadow user involved.
        if ($this->acceptCommunityFollow($signerId)) {
            return;
        }

        $remote = RemoteActor::findOne(['ap_id' => $signerId]);
        if ($remote === null) {
            return; // we never followed them → no pending follow to accept
        }
        // Accept.object may be an embedded Follow OR a bare string (its AP id) — Mastodon sends a string.
        $inner = $activity['object'] ?? null;
        if (is_array($inner) && ($inner['type'] ?? 'Follow') !== 'Follow') {
            return; // an embedded non-Follow object; ignore
        }
        $follows = FederationFollow::findAll([
            'remote_actor_id' => $remote->id,
            'direction' => FederationFollow::DIRECTION_OUTBOUND,
            'state' => FederationFollow::STATE_PENDING,
        ]);
        foreach ($follows as $follow) {
            $follow->state = FederationFollow::STATE_ACCEPTED;
            $follow->save();
        }
    }

    /** Ingest a followed remote actor's top-level Note as a Post on the shadow profile. */
    private function ingestRemotePost(array $note, RemoteActor $remote): void
    {
        // Only ingest from actors a local user actually follows (we only receive such posts anyway).
        $followed = FederationFollow::find()
            ->where(['remote_actor_id' => $remote->id, 'direction' => FederationFollow::DIRECTION_OUTBOUND])
            ->exists();
        if (!$followed) {
            return;
        }
        $noteId = (string) ($note['id'] ?? '');
        if ($noteId === '' || \humhub\modules\activitypub\models\FederationObject::find()->where(['ap_id' => $noteId])->exists()) {
            return; // malformed or already ingested
        }
        $shadow = User::findOne($remote->user_id);
        if ($shadow === null) {
            return;
        }

        $parsed = FederatedHtml::extractTrailingHashtags(FederatedHtml::toText($note['content'] ?? null));
        $message = FederatedHtml::applyCustomEmoji($parsed['text'], $note['tag'] ?? []);
        $post = new \humhub\modules\post\models\Post($shadow, \humhub\modules\content\models\Content::VISIBILITY_PUBLIC, [
            'message' => $message,
        ]);
        $post->created_by = $shadow->id;
        $post->autoFollow = false;
        $post->content->created_by = $shadow->id; // queue has no logged-in user; Content requires created_by
        $post->silentContentCreation = true;       // no per-post notification (Mastodon-like timeline behavior)
        try {
            if (!$post->save()) {
                Yii::warning('ActivityPub ingest post failed: ' . implode(', ', $post->getErrorSummary(true)), 'activitypub');
                return;
            }
        } catch (\Throwable $e) {
            Yii::warning('ActivityPub ingest post error: ' . $e->getMessage(), 'activitypub');
            return;
        }

        $obj = new \humhub\modules\activitypub\models\FederationObject();
        $obj->ap_id = $noteId;
        $obj->direction = \humhub\modules\activitypub\models\FederationObject::DIRECTION_REMOTE;
        $obj->object_type = 'Note';
        $obj->model_class = \humhub\modules\post\models\Post::class;
        $obj->model_id = $post->id;
        $obj->save();

        $this->attachTopics($post, $parsed['tags']);
        (new InboundInteractionService())->attachRemoteImages($post, $note);
    }

    /** Attach the parsed trailing hashtags as HumHub topics to the ingested post. */
    private function attachTopics(Post $post, array $tagNames): void
    {
        if ($tagNames === []) {
            return;
        }
        $content = $post->content;
        $models = [];
        foreach ($tagNames as $name) {
            $name = trim(mb_substr((string) $name, 0, 100));
            if ($name === '') {
                continue;
            }
            // Find-or-create per name within this container (dedupe; no permission gate).
            $topic = Topic::find()->where(['name' => $name, 'contentcontainer_id' => $content->contentcontainer_id])->one();
            if ($topic === null) {
                $topic = new Topic(['name' => $name, 'contentcontainer_id' => $content->contentcontainer_id]);
                if (!$topic->save()) {
                    continue;
                }
            }
            $models[] = $topic;
        }
        if ($models !== []) {
            (new ContentTagService($post->content))->addTags($models);
        }
    }

    /** Extract an object id from an AP value that may be a string or an embedded object. */
    private function objectId($value): string
    {
        if (is_array($value)) {
            return (string) ($value['id'] ?? '');
        }
        return (string) $value;
    }

    private function resolveFollowTarget($object): ?User
    {
        $url = is_array($object) ? ($object['id'] ?? '') : (string) $object;
        if ($url === '') {
            return null;
        }
        $actor = LocalActor::findOne(['ap_id' => $url]);
        if ($actor === null || $actor->user_id === null) {
            return null;
        }
        return User::findOne($actor->user_id);
    }

    private function sendAccept(User $localUser, RemoteActor $remote, array $followActivity): void
    {
        $signer = LocalActor::findOne(['user_id' => $localUser->id]);
        if ($signer === null) {
            return;
        }

        $accept = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $signer->ap_id . '/accepts/' . bin2hex(random_bytes(8)),
            'type' => 'Accept',
            'actor' => $signer->ap_id,
            'object' => [
                'id' => $followActivity['id'] ?? null,
                'type' => 'Follow',
                'actor' => $remote->ap_id,
                'object' => $signer->ap_id,
            ],
        ];

        // Deliver the Accept to the follower's PERSONAL inbox — a directed
        // activity. The shared inbox is for broadcast and silently drops an
        // unaddressed directed Accept (it returns 202 but never routes it).
        $inbox = $remote->inbox_url ?: $remote->shared_inbox_url;
        if ($inbox === null || $inbox === '') {
            return;
        }
        // Deliver via a retryable per-inbox job (decoupled from inbox processing).
        Yii::$app->queue->push(new DeliverToInbox([
            'signerUserId' => (int) $localUser->id,
            'inboxUrl' => $inbox,
            'activityJson' => json_encode($accept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }
}
