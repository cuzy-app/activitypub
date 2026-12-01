<?php

namespace humhub\modules\activitypub;

use humhub\helpers\ControllerHelper;
use humhub\models\RecordMap;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\events\ContentStateEvent;
use humhub\modules\content\interfaces\ContentOwner;
use humhub\modules\content\models\Content;
use humhub\modules\content\widgets\richtext\RichText;
use humhub\modules\activitypub\jobs\DeliverActivity;
use humhub\modules\activitypub\jobs\DeliverToInbox;
use humhub\modules\activitypub\jobs\RefreshRemoteActor;
use humhub\modules\activitypub\jobs\RefreshRemotePost;
use humhub\modules\activitypub\models\FederationFollow;
use humhub\modules\activitypub\models\FederationObject;
use humhub\modules\activitypub\models\LocalActor;
use humhub\modules\activitypub\models\RemoteActor;
use humhub\modules\activitypub\services\DiscoveryPolicy;
use humhub\modules\activitypub\services\FederatedUserSource;
use humhub\modules\activitypub\services\FederationContentPolicy;
use humhub\modules\activitypub\services\FederationUrl;
use humhub\modules\activitypub\services\KeyManager;
use humhub\modules\activitypub\services\NoteSerializer;
use humhub\modules\activitypub\services\PersonSerializer;
use humhub\modules\activitypub\services\RemoteTargetResolver;
use humhub\modules\activitypub\services\UrlSafety;
use humhub\modules\like\models\Like;
use humhub\modules\post\models\Post;
use humhub\modules\ui\menu\MenuLink;
use humhub\modules\ui\widgets\CounterSetItem;
use humhub\modules\user\events\FollowEvent;
use humhub\modules\user\models\Profile;
use humhub\modules\user\models\User;
use Yii;

class Events
{
    /** Content published → Create{Note} to the author's followers. */
    public static function onContentStateChanged(ContentStateEvent $event): void
    {
        if ((int) $event->newState !== Content::STATE_PUBLISHED) {
            return;
        }
        $content = $event->content;
        $record = $content->getPolymorphicRelation();
        if (!$record instanceof Post || !FederationContentPolicy::mayFederate($content)) {
            return;
        }

        $author = $content->createdBy;
        if ($author === null) {
            return;
        }
        $actor = (new KeyManager())->getOrCreateForUser($author);

        $noteId = $actor->ap_id . '/notes/' . $content->id;
        $serializer = new NoteSerializer();
        $note = $serializer->note(
            $actor->ap_id,
            $noteId,
            RichText::convert((string) $record->message, RichText::FORMAT_HTML),
            date('c', strtotime((string) $content->created_at)),
            self::absoluteUrl($content),
            self::attachments($record, $serializer)
        );
        $activity = $serializer->wrap('Create', $actor->ap_id, $note, $noteId . '/activity');

        // Record the mapping so the outbox and later Update/Delete can resolve it.
        self::recordObject($noteId, 'Note', Post::class, $record->id);

        Yii::$app->queue->push(new DeliverActivity([
            'localUserId' => $author->id,
            'activityJson' => json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    /** Post soft-deleted → Delete{Note}. */
    public static function onContentDeleted($event): void
    {
        $record = $event->sender;
        if (!$record instanceof Post) {
            return;
        }
        $noteId = self::existingNoteId(Post::class, $record->id);
        if ($noteId === null) {
            return; // was never federated
        }
        $content = $record->content;
        $author = $content?->createdBy;
        if ($author === null) {
            return;
        }
        $actor = (new KeyManager())->getOrCreateForUser($author);
        $activity = (new NoteSerializer())->delete($actor->ap_id, $noteId, $noteId . '/delete');

        Yii::$app->queue->push(new DeliverActivity([
            'localUserId' => $author->id,
            'activityJson' => json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    private static function attachments(Post $record, NoteSerializer $serializer): array
    {
        $out = [];
        foreach ($record->fileManager->findAll() as $file) {
            $out[] = $serializer->attachment((string) $file->mime_type, $file->getUrl([], true));
        }
        return $out;
    }

    private static function recordObject(string $apId, string $type, string $modelClass, int $modelId): void
    {
        if (FederationObject::find()->where(['ap_id' => $apId])->exists()) {
            return;
        }
        $obj = new FederationObject();
        $obj->ap_id = $apId;
        $obj->direction = FederationObject::DIRECTION_LOCAL;
        $obj->object_type = $type;
        $obj->model_class = $modelClass;
        $obj->model_id = $modelId;
        $obj->save();
    }

    /** A LocalActor for a user that may federate as an actor, or null (shadow user / not discoverable). */
    private static function federatableActor(int $userId): ?LocalActor
    {
        $user = User::findOne($userId);
        if ($user === null) {
            return null;
        }
        if (RemoteActor::findOne(['user_id' => $user->id]) !== null) {
            return null; // a federated shadow user — its actions are inbound, never re-federated (loop guard)
        }
        if (!DiscoveryPolicy::isDiscoverable($user)) {
            return null; // no fetchable actor → remote can't verify; skip
        }
        return (new KeyManager())->getOrCreateForUser($user);
    }

    private static function existingNoteId(string $modelClass, int $modelId): ?string
    {
        $obj = FederationObject::findOne([
            'model_class' => $modelClass,
            'model_id' => $modelId,
            'direction' => FederationObject::DIRECTION_LOCAL,
        ]);
        return $obj?->ap_id;
    }

    /** Absolute permalink robust in console (queue) context where request hostInfo may be unset. */
    private static function absoluteUrl(Content $content): string
    {
        $url = $content->getUrl(true);
        $parts = parse_url($url);
        if (!empty($parts['host'])) {
            return $url;
        }
        return FederationUrl::base() . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** A local user followed someone → if it's a remote shadow actor, send a Follow. */
    public static function onFollowCreated(FollowEvent $event): void
    {
        $follower = $event->user;
        $target = $event->target;
        if (!$follower instanceof User || !$target instanceof User) {
            return;
        }
        $remote = RemoteActor::findOne(['user_id' => $target->id]);
        if ($remote === null) {
            return; // target is a normal local user, not a federated account
        }
        if (!DiscoveryPolicy::isDiscoverable($follower)) {
            Yii::warning('ActivityPub: follower ' . $follower->id . ' is not federatable; remote follow not sent', 'activitypub');
            return;
        }

        $signer = (new KeyManager())->getOrCreateForUser($follower);

        $follow = FederationFollow::findOne([
            'local_user_id' => $follower->id,
            'remote_actor_id' => $remote->id,
            'direction' => FederationFollow::DIRECTION_OUTBOUND,
        ]);
        if ($follow !== null && $follow->state === FederationFollow::STATE_ACCEPTED) {
            return; // already following; avoid sending a duplicate Follow on re-save
        }
        if ($follow === null) {
            $follow = new FederationFollow();
            $follow->local_user_id = $follower->id;
            $follow->remote_actor_id = $remote->id;
            $follow->direction = FederationFollow::DIRECTION_OUTBOUND;
        }
        $follow->state = FederationFollow::STATE_PENDING;
        $follow->activity_ap_id = $signer->ap_id . '/follows/' . bin2hex(random_bytes(8));
        $follow->save();

        $activity = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $follow->activity_ap_id,
            'type' => 'Follow',
            'actor' => $signer->ap_id,
            'object' => $remote->ap_id,
        ];
        Yii::$app->queue->push(new DeliverToInbox([
            'signerUserId' => $follower->id,
            'inboxUrl' => $remote->inbox_url,
            'activityJson' => json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    /** A local user unfollowed a remote shadow actor → send Undo{Follow}. */
    public static function onFollowRemoved(FollowEvent $event): void
    {
        $follower = $event->user;
        $target = $event->target;
        if (!$follower instanceof User || !$target instanceof User) {
            return;
        }
        $remote = RemoteActor::findOne(['user_id' => $target->id]);
        if ($remote === null) {
            return;
        }
        $follow = FederationFollow::findOne([
            'local_user_id' => $follower->id,
            'remote_actor_id' => $remote->id,
            'direction' => FederationFollow::DIRECTION_OUTBOUND,
        ]);
        if ($follow === null) {
            return;
        }
        $signer = LocalActor::findOne(['user_id' => $follower->id]);
        if ($signer !== null) {
            $undo = [
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => $signer->ap_id . '/undos/' . bin2hex(random_bytes(8)),
                'type' => 'Undo',
                'actor' => $signer->ap_id,
                'object' => [
                    'id' => $follow->activity_ap_id,
                    'type' => 'Follow',
                    'actor' => $signer->ap_id,
                    'object' => $remote->ap_id,
                ],
            ];
            Yii::$app->queue->push(new DeliverToInbox([
                'signerUserId' => $follower->id,
                'inboxUrl' => $remote->inbox_url,
                'activityJson' => json_encode($undo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]));
        }
        $follow->delete();
    }

    /** The remote Note a like targets — a remote post (content) or a remote comment (addon) — or null. */
    private static function likeTarget($like): ?array
    {
        $addonId = $like->content_addon_record_id;
        if ($addonId instanceof \yii\db\Expression) {
            $addonId = null; // freshly-saved post-like carries Expression('NULL'), not real null
        }
        $resolver = new RemoteTargetResolver();
        if (empty($addonId)) {
            return $resolver->resolve((int) $like->content_id); // like on a post
        }
        // A like on an addon (e.g. a comment): content_addon_record_id is a RecordMap
        // id, NOT the addon's primary key — resolve it to the real record first.
        $addon = RecordMap::getById((int) $addonId, ContentOwner::class);
        if (!$addon instanceof Comment) {
            return null; // only comment-likes are federated
        }
        return $resolver->resolveComment((int) $addon->id);
    }

    /** Local user liked a remote post or remote comment → send Like to its author. */
    public static function onLikeCreated($event): void
    {
        $like = $event->sender;
        $actor = self::federatableActor((int) $like->created_by);
        if ($actor === null) {
            return; // not a local federatable user (shadow user or non-discoverable)
        }
        $target = self::likeTarget($like);
        if ($target === null) {
            return; // not a like on a remote post or remote comment
        }

        $likeApId = $actor->ap_id . '/likes/' . bin2hex(random_bytes(8));
        self::recordObject($likeApId, 'Like', Like::class, (int) $like->id);

        $activity = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $likeApId,
            'type' => 'Like',
            'actor' => $actor->ap_id,
            'object' => $target['noteApId'],
        ];
        Yii::$app->queue->push(new DeliverToInbox([
            'signerUserId' => (int) $like->created_by,
            'inboxUrl' => $target['remote']->inbox_url,
            'activityJson' => json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    /** Local comment → federate it: reply to a remote comment, reply to a remote post, or fan out on a local federated post. */
    public static function onCommentCreated($event): void
    {
        $comment = $event->sender;
        $actor = self::federatableActor((int) $comment->created_by);
        if ($actor === null) {
            return; // shadow user (inbound comment — loop guard) or non-federatable
        }

        if (!empty($comment->parent_comment_id)) {
            // Reply to a comment → federate only if the parent is a remote comment.
            $target = (new RemoteTargetResolver())->resolveComment((int) $comment->parent_comment_id);
            if ($target !== null) {
                self::sendReplyToRemote($comment, $actor, $target);
            }
            return; // replies to local comments are out of scope
        }

        $target = (new RemoteTargetResolver())->resolve((int) $comment->content_id);
        if ($target === null) {
            self::federateReplyToLocalPost($comment, $actor);
            return;
        }
        self::sendReplyToRemote($comment, $actor, $target);
    }

    /** Local user's display name changed → Update{Person} to their remote followers. */
    public static function onProfileUpdated($event): void
    {
        $profile = $event->sender;
        if (!$profile instanceof Profile) {
            return;
        }
        $changed = $event->changedAttributes ?? [];
        if (!array_key_exists('firstname', $changed)
            && !array_key_exists('lastname', $changed)
            && !array_key_exists('about', $changed)) {
            return; // nothing federatable changed (name or bio)
        }

        $user = $profile->user;
        if ($user !== null) {
            self::sendActorUpdate($user);
        }
    }

    /** Local user changed avatar/banner → Update{Person} (no core image-change event, so via the user ImageController's afterAction). */
    public static function onProfileImageChanged($event): void
    {
        $imageActions = ['upload', 'banner-upload', 'crop', 'crop-banner', 'delete'];
        if (!in_array($event->action->id ?? '', $imageActions, true)) {
            return;
        }
        $container = $event->sender->contentContainer ?? null;
        if ($container instanceof User) {
            self::sendActorUpdate($container);
        }
    }

    /** Adds a top-level "Fediverse" entry to the user account navigation (its own nav point, not buried under Settings). */
    public static function onAccountMenuInit($event): void
    {
        if (Yii::$app->user->isGuest || !DiscoveryPolicy::isGloballyEnabled()) {
            return;
        }
        $event->sender->addEntry(new MenuLink([
            'label' => Yii::t('ActivitypubModule.base', 'Fediverse'),
            'id' => 'account-activitypub',
            'icon' => 'globe',
            'url' => ['/activitypub/settings'],
            'sortOrder' => 125,
            'isActive' => ControllerHelper::isActivePath('activitypub', 'settings'),
        ]));
    }

    /** Profile menu: add a link to the original remote profile (federated shadow users only) + lazy-refresh. */
    public static function onProfileMenuInit($event): void
    {
        $user = $event->sender->user ?? null;
        if (!$user instanceof User) {
            return;
        }
        $remote = RemoteActor::findOne(['user_id' => $user->id]);
        if ($remote === null) {
            return;
        }
        self::lazyRefreshRemoteActor($remote);

        $event->sender->addEntry(new MenuLink([
            'label' => Yii::t('ActivitypubModule.base', 'Fediverse profile'),
            'id' => 'profile-activitypub',
            'icon' => 'globe',
            'url' => UrlSafety::httpUrlOrNull($remote->profile_url) ?? UrlSafety::httpUrlOrNull($remote->ap_id) ?? '#',
            'htmlOptions' => ['target' => '_blank', 'rel' => 'noopener'],
            'sortOrder' => 400,
            'isActive' => false,
        ]));
    }

    /** Profile header: replace the misleading local-graph counters with the real remote counts (or hide them). */
    public static function onProfileHeaderCounterSet($event): void
    {
        $widget = $event->sender;
        $user = $widget->user ?? null;
        if (!$user instanceof User) {
            return;
        }
        $remote = RemoteActor::findOne(['user_id' => $user->id]);
        if ($remote === null) {
            return; // local user → leave native counters untouched
        }

        $counters = [];
        if ($remote->followers_count !== null) {
            $counters[] = new CounterSetItem([
                'label' => Yii::t('ActivitypubModule.base', 'Followers'),
                'value' => (int) $remote->followers_count,
                'url' => null,
            ]);
        }
        if ($remote->following_count !== null) {
            $counters[] = new CounterSetItem([
                'label' => Yii::t('ActivitypubModule.base', 'Following'),
                'value' => (int) $remote->following_count,
                'url' => null,
            ]);
        }

        if (empty($counters)) {
            $event->isValid = false; // no real numbers yet → hide rather than mislead
            return;
        }
        $widget->counters = $counters;
    }

    /** Enqueue a background refresh of a remote actor if its cached data is stale or counts are missing. */
    private static function lazyRefreshRemoteActor(RemoteActor $remote): void
    {
        $ttl = 24 * 3600;
        $last = $remote->last_refreshed_at ? strtotime((string) $remote->last_refreshed_at) : 0;
        $stale = !$last || (time() - $last) >= $ttl;
        $missingCounts = $remote->followers_count === null && $remote->following_count === null;
        if (!$stale && !$missingCounts) {
            return;
        }
        // De-dupe concurrent enqueues for the same actor within a short window.
        $cache = Yii::$app->cache;
        $key = 'activitypub.refresh.' . $remote->id;
        if ($cache->get($key)) {
            return;
        }
        $cache->set($key, 1, 600);
        Yii::$app->queue->push(new RefreshRemoteActor(['remoteActorId' => (int) $remote->id]));
    }

    /** Remote profiles: drop the meaningless local-graph sidebar panels and add the remote-account panel. */
    public static function onProfileSidebarInit($event): void
    {
        $sidebar = $event->sender;
        $user = $sidebar->user ?? null;
        if (!$user instanceof User || RemoteActor::findOne(['user_id' => $user->id]) === null) {
            return;
        }
        $sidebar->removeWidget('humhub\modules\user\widgets\UserSpaces');
        $sidebar->removeWidget('humhub\modules\user\widgets\UserFollower');
        $sidebar->removeWidget('humhub\modules\friendship\widgets\FriendsPanel');
        $sidebar->addWidget('humhub\modules\activitypub\widgets\RemoteAccountInfo', ['user' => $user], ['sortOrder' => 5]);
    }

    /** Hide the "Add Friend" button on remote profiles (a request to a login-disabled shadow user is pointless). */
    public static function onFriendshipButton($event): void
    {
        $user = $event->sender->user ?? null;
        if ($user instanceof User && RemoteActor::findOne(['user_id' => $user->id]) !== null) {
            $event->isValid = false;
        }
    }

    /** Remote posts: keep native like/comment (federates out), add a separate Fediverse-engagement indicator. */
    public static function onWallEntryLinksRun($event): void
    {
        $apId = self::remotePostApId($event->sender->object ?? null);
        if ($apId === null) {
            return;
        }
        self::lazyRefreshRemotePost($apId);
        $event->sender->addWidget('humhub\modules\activitypub\widgets\RemotePostEngagement', ['apId' => $apId], ['sortOrder' => 100]);
    }

    /** If the wall object is an ingested remote post, return its Note AP id; else null. */
    private static function remotePostApId($object): ?string
    {
        if (!$object instanceof Post) {
            return null;
        }
        $authorId = (int) ($object->content->created_by ?? 0);
        if ($authorId === 0 || RemoteActor::findOne(['user_id' => $authorId]) === null) {
            return null; // local post — leave native UI untouched
        }
        $fed = FederationObject::findOne([
            'direction' => FederationObject::DIRECTION_REMOTE,
            'object_type' => 'Note',
            'model_class' => Post::class,
            'model_id' => $object->id,
        ]);
        return $fed?->ap_id;
    }

    /** Enqueue a background refresh of a remote post's cached counts if absent/expired (6h TTL). */
    private static function lazyRefreshRemotePost(string $apId): void
    {
        $cache = Yii::$app->cache;
        if ($cache->get('activitypub.poststats.' . md5($apId)) !== false) {
            return; // fresh within TTL
        }
        $lock = 'activitypub.poststats.lock.' . md5($apId);
        if ($cache->get($lock)) {
            return;
        }
        $cache->set($lock, 1, 600);
        Yii::$app->queue->push(new RefreshRemotePost(['apId' => $apId]));
    }

    /** Build + fan out an Update{Person} for a local user (no-op if not federatable or has no followers). */
    private static function sendActorUpdate(User $user): void
    {
        $actor = self::federatableActor((int) $user->id);
        if ($actor === null) {
            return; // shadow user (loop guard) or not federatable
        }

        $hasFollowers = FederationFollow::find()->where([
            'local_user_id' => $user->id,
            'direction' => FederationFollow::DIRECTION_INBOUND,
            'state' => FederationFollow::STATE_ACCEPTED,
        ])->exists();
        if (!$hasFollowers) {
            return; // nobody to notify
        }

        $serializer = new PersonSerializer();
        $extras = PersonSerializer::profileExtras($user);
        $document = $serializer->serialize($actor, $user->displayName, $user->getUrl(true), $extras['summary'], $extras['icon'], $extras['image']);
        $activity = $serializer->updateActivity($actor, $document, $actor->ap_id . '#updates/' . bin2hex(random_bytes(8)));

        Yii::$app->queue->push(new DeliverActivity([
            'localUserId' => (int) $user->id,
            'activityJson' => json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    /** Deliver $comment as a Create{Note, inReplyTo: $target Note} to the remote author in $target. */
    private static function sendReplyToRemote($comment, LocalActor $actor, array $target): void
    {
        $noteApId = $actor->ap_id . '/comments/' . (int) $comment->id;
        self::recordObject($noteApId, 'Note', Comment::class, (int) $comment->id);

        $published = date('c', strtotime((string) $comment->created_at));
        $note = [
            'id' => $noteApId,
            'type' => 'Note',
            'attributedTo' => $actor->ap_id,
            'content' => RichText::convert((string) $comment->message, RichText::FORMAT_HTML),
            'inReplyTo' => $target['noteApId'],
            'published' => $published,
            'to' => [$target['remote']->ap_id],
            'cc' => ['https://www.w3.org/ns/activitystreams#Public'],
        ];
        $create = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $noteApId . '/activity',
            'type' => 'Create',
            'actor' => $actor->ap_id,
            'published' => $published,
            'to' => [$target['remote']->ap_id],
            'cc' => ['https://www.w3.org/ns/activitystreams#Public'],
            'object' => $note,
        ];
        Yii::$app->queue->push(new DeliverToInbox([
            'signerUserId' => (int) $comment->created_by,
            'inboxUrl' => $target['remote']->inbox_url,
            'activityJson' => json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    /** A top-level comment on a LOCAL federated post → fan the reply out to the post author's remote followers. */
    private static function federateReplyToLocalPost($comment, LocalActor $actor): void
    {
        $content = Content::findOne((int) $comment->content_id);
        if ($content === null) {
            return;
        }
        $record = $content->getPolymorphicRelation();
        if (!$record instanceof Post) {
            return;
        }
        $postNoteId = self::existingNoteId(Post::class, (int) $record->id);
        if ($postNoteId === null || !FederationContentPolicy::mayFederate($content)) {
            return; // never federated, or no longer public → nothing to fan the reply out to
        }
        $postAuthor = $content->createdBy;
        if ($postAuthor === null) {
            return;
        }
        $authorActor = LocalActor::findOne(['user_id' => $postAuthor->id]);
        if ($authorActor === null) {
            return;
        }

        $noteApId = $actor->ap_id . '/comments/' . (int) $comment->id;
        self::recordObject($noteApId, 'Note', Comment::class, (int) $comment->id);

        $published = date('c', strtotime((string) $comment->created_at));
        $note = [
            'id' => $noteApId,
            'type' => 'Note',
            'attributedTo' => $actor->ap_id,
            'content' => RichText::convert((string) $comment->message, RichText::FORMAT_HTML),
            'inReplyTo' => $postNoteId,
            'published' => $published,
            'to' => [$authorActor->ap_id],
            'cc' => ['https://www.w3.org/ns/activitystreams#Public'],
        ];
        $create = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $noteApId . '/activity',
            'type' => 'Create',
            'actor' => $actor->ap_id,
            'published' => $published,
            'to' => [$authorActor->ap_id],
            'cc' => ['https://www.w3.org/ns/activitystreams#Public'],
            'object' => $note,
        ];
        Yii::$app->queue->push(new DeliverActivity([
            'localUserId' => (int) $postAuthor->id,        // deliver to the post author's followers
            'signerUserId' => (int) $comment->created_by,  // signed by the commenter
            'activityJson' => json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    /**
     * Display-name callbacks configured elsewhere (e.g. config.php
     * modules.user.displayNameCallback). Preserved so we delegate to them for
     * non-federated users instead of clobbering them.
     */
    private static $previousDisplayNameCallback = null;
    private static $previousDisplayNameSubCallback = null;

    /** Set the display-name callbacks so federated users render from their Fediverse fields. */
    public static function onBeforeRequest(): void
    {
        $userModule = Yii::$app->getModule('user');

        // Capture any callback configured elsewhere (but never our own) so the
        // non-federated branches below can defer to it rather than overriding it.
        if ($userModule->displayNameCallback !== null
            && $userModule->displayNameCallback !== [self::class, 'displayName']) {
            self::$previousDisplayNameCallback = $userModule->displayNameCallback;
        }
        if ($userModule->displayNameSubCallback !== null
            && $userModule->displayNameSubCallback !== [self::class, 'displayNameSub']) {
            self::$previousDisplayNameSubCallback = $userModule->displayNameSubCallback;
        }

        $userModule->displayNameCallback = [self::class, 'displayName'];
        $userModule->displayNameSubCallback = [self::class, 'displayNameSub'];

        // Render Mastodon custom-emoji (markdown images whose alt is a ":code:") at text size.
        Yii::$app->view->registerCss(
            'img[alt^=":"][alt$=":"]{height:1.4em;width:auto;vertical-align:middle;margin:0 1px;}',
            [],
            'activitypub-custom-emoji'
        );
    }

    /** Federated users → their Fediverse display name (fallback handle/username); others → HumHub default. */
    public static function displayName($user): string
    {
        if (!$user instanceof User) {
            return '';
        }
        if ($user->user_source === FederatedUserSource::ID && $user->profile !== null) {
            $dn = trim((string) $user->profile->activitypub_displayname);
            if ($dn !== '') {
                return $dn;
            }
            $handle = trim((string) $user->profile->activitypub_handle);
            return $handle !== '' ? $handle : $user->username;
        }
        // Non-federated users: defer to a callback configured elsewhere (e.g. config.php)
        // which onBeforeRequest would otherwise have overwritten.
        if (self::$previousDisplayNameCallback !== null) {
            return (string) call_user_func(self::$previousDisplayNameCallback, $user);
        }
        // HumHub default (mirrors User::getDisplayName)
        $name = '';
        if ($user->profile !== null && Yii::$app->settings->get('displayNameFormat') === '{profile.firstname} {profile.lastname}') {
            $name = $user->profile->firstname . ' ' . $user->profile->lastname;
        }
        return ($name === '' || $name === ' ') ? $user->username : $name;
    }

    /** Federated users → their handle as the secondary line; others → HumHub default sub. */
    public static function displayNameSub($user): string
    {
        if (!$user instanceof User || $user->profile === null) {
            return '';
        }
        if ($user->user_source === FederatedUserSource::ID) {
            return trim((string) $user->profile->activitypub_handle);
        }
        // Non-federated users: defer to a sub-callback configured elsewhere if present.
        if (self::$previousDisplayNameSubCallback !== null) {
            return (string) call_user_func(self::$previousDisplayNameSubCallback, $user);
        }
        return $user->profile->getFieldValue(Yii::$app->settings->get('displayNameSubFormat', ''), false, false) ?? '';
    }

    /**
     * Stamp the canonical Fediverse handle (@username@domain) into a LOCAL user's
     * activitypub_handle profile field, so it can be shown as the display-name subtitle
     * (Administration → Settings → Appearance → "User Display Name Subtitle" →
     * "Fediverse Handle"). Federated shadow users are skipped — their handle comes from
     * the remote actor. Written via updateAttributes so it does not re-fire profile
     * save events (no recursion) and is a no-op when already correct.
     */
    public static function ensureLocalHandle(User $user): void
    {
        if ($user->user_source === FederatedUserSource::ID) {
            return;
        }
        $profile = $user->profile;
        if ($profile === null || trim((string) $user->username) === '') {
            return;
        }
        $handle = mb_substr('@' . FederationUrl::normalizeHandle($user->username) . '@' . FederationUrl::domain(), 0, 255);
        if ((string) $profile->activitypub_handle !== $handle) {
            $profile->updateAttributes(['activitypub_handle' => $handle]);
        }
    }

    /** New user → stamp their local @user@domain handle into the profile field. */
    public static function onProfileAfterInsert($event): void
    {
        $profile = $event->sender;
        if ($profile instanceof Profile && $profile->user !== null) {
            self::ensureLocalHandle($profile->user);
        }
    }

    /** Username change → keep the stored local handle in sync. */
    public static function onUserAfterUpdate($event): void
    {
        $user = $event->sender;
        if ($user instanceof User && array_key_exists('username', $event->changedAttributes ?? [])) {
            self::ensureLocalHandle($user);
        }
    }

    /** Register the Fediverse UserSource so it governs federated shadow users. */
    public static function onUserSourceCollectionSet($event): void
    {
        $event->parameters['userSources'][FederatedUserSource::ID] = ['class' => FederatedUserSource::class];
    }

    /** Local user removed a like on a remote post or comment → send Undo{Like}. */
    public static function onLikeRemoved($event): void
    {
        $like = $event->sender;
        $obj = FederationObject::findOne([
            'model_class' => Like::class,
            'model_id' => (int) $like->id,
            'direction' => FederationObject::DIRECTION_LOCAL,
            'object_type' => 'Like',
        ]);
        if ($obj === null) {
            return; // this like was never federated
        }
        $signer = LocalActor::findOne(['user_id' => (int) $like->created_by]);
        $target = self::likeTarget($like);
        if ($signer !== null && $target !== null) {
            $undo = [
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => $signer->ap_id . '/undos/' . bin2hex(random_bytes(8)),
                'type' => 'Undo',
                'actor' => $signer->ap_id,
                'object' => [
                    'id' => $obj->ap_id,
                    'type' => 'Like',
                    'actor' => $signer->ap_id,
                    'object' => $target['noteApId'],
                ],
            ];
            Yii::$app->queue->push(new DeliverToInbox([
                'signerUserId' => (int) $like->created_by,
                'inboxUrl' => $target['remote']->inbox_url,
                'activityJson' => json_encode($undo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]));
        }
        $obj->delete();
    }
}
