# ActivityPub module: developer guide

Endpoints, data flows, the activity support matrix, known gaps and the roadmap of this
module. State as of October 2026 (version 0.1.0, unreleased); verify against the code
before relying on details. Protocol background (what Mastodon and Lemmy expect, HTTP
Signatures, FEPs) and HumHub module conventions live in the
[`activitypub-engineering`](https://github.com/cuzy-app/activitypub-engineering-skills)
skill.

## Endpoints (`config.php` URL rules — order matters)

| Route | Handler | Notes |
|---|---|---|
| `GET /.well-known/webfinger?resource=acct:…` | `WebfingerController` | Instance actor or a discoverable user (by `LocalActor.preferred_username`, then raw username). Creates actor + keys lazily. Links: `self`, profile page, `http://ostatus.org/schema/1.0/subscribe` → `/authorize_interaction?uri={uri}`. |
| `GET /.well-known/nodeinfo`, `/nodeinfo/2.1` | `NodeinfoController` | Software `humhub-activitypub`, version from `module.json`. Usage hard-coded to 0. |
| `GET /activitypub/instance-actor` | `ActorController::actionInstance` | `Application` actor; only when federation is enabled. |
| `GET /activitypub/actor/space/<guid>` | `ActorController::actionSpace` | `Group` actor of a coupled community Space. Must precede the generic actor rule. |
| `GET /activitypub/actor/<guid>` | `ActorController::actionIndex` | `Person`; 404 unless discoverable. |
| `GET /activitypub/actor/<guid>/followers`, `/following` | `ActorController` | Paged `OrderedCollection`, 50/page, federated follows only. |
| `GET /activitypub/actor/<guid>/outbox` | `OutboxController` | Paged, 20/page, `Create` items referencing Notes by id. |
| `POST /activitypub/inbox`, `/activitypub/actor/space/<guid>/inbox` | `InboxController::actionShared` | Shared inbox. |
| `POST /activitypub/actor/<guid>/inbox` | `InboxController::actionUser` | Personal inbox; same processing. |
| `/authorize_interaction?uri=` | `RemoteInteractionController` | Login required; confirm remote follow / join community. |
| `/activitypub/settings[/publish,/follow,/unfollow]` | `SettingsController` | Per-user page. |
| `/activitypub/admin/index`, `/admin/activity-log` | `AdminController` | Global settings, stats, debug log viewer. |

Public endpoints: `$access = null`, `enableSession = false`; inbox also disables CSRF. JSON is
written raw with `application/activity+json` or `application/jrd+json`.

## Inbound flow

1. `InboxController::accept()`: 400 if federation is off; per-IP rate limit (300/min, then 429);
   400 without body or `Signature`; 401 if the `Signature` has no `keyId` (not draft-cavage, e.g. RFC 9421,
   so the sender falls back to draft-cavage); **403 if the `keyId` or the `actor` of the (still unverified)
   activity is on a blocked domain** (`DomainBlocklist`); captures all headers lowercased (fills host/content-type/
   content-length from `$_SERVER`); queues `ProcessInboxActivity{rawBody, headers, requestPath,
   canonicalPath, targetGuid}`; answers **202**.
2. `ProcessInboxActivity::run()`: drops malformed JSON or missing `type`/`actor`, and an activity whose
   actor is on a domain blocked since it was queued (logged `rejected`).
3. `authenticate()` — nothing persisted yet:
   1. parse `Signature` (`keyId`, `headers`, `signature` required);
   2. `(request-target)`, `host`, `digest` and `date` or `(created)` must be signed; `digest` must match
      SHA-256 of the raw body;
   3. `Date` and/or `created` ≤ 1 h old, ≤ 5 min in the future (`expires`, if signed, not passed);
   4. fetch the activity's `actor` (signed GET as instance actor); the document must be served from its
      own `id` (`fetchActorDocument`, no redirects);
   5. `RemoteActorResolver::actorKeyPem()`: only a key the actor document references — an entry of its
      `publicKey` (object, array or URI) whose `id` equals `keyId` (fragment included; `owner`, if set,
      must be the actor). If that entry has no PEM, the `keyId` document is fetched, only on the actor's
      host, and its key needs `id` = `keyId` and `owner` = actor (Mastodon `#main-key`, GoToSocial
      `/main-key`, BookWyrm `/#main-key`). An unreferenced key (e.g. a file uploaded to the same host)
      is refused. Keys are fetched for every activity, not cached, so key
      rotation needs no refetch logic;
   6. verify with that key against every candidate signing string: {received, canonical} path ×
      {received Host, `FederationUrl::domain()`}.
4. Dispatch (`switch` in `run()`):
   - **Follow** → target must be a `LocalActor` with `user_id`. Persist actor, upsert inbound follow
     as accepted, queue `Accept{Follow}` to the follower's **personal** inbox.
   - **Undo** (known actor only) → `Undo{Follow}` deletes the inbound follow; `Undo{Like}` removes
     the like. Other inner types ignored.
   - **Create{Note}** →
     - no `inReplyTo`: ingested as a `Post` on the shadow user's profile **only if** the RemoteActor
       exists and an outbound follow to it exists (`ingestRemotePost`). Trailing hashtags → Topics,
       custom emoji → images, images → Files, REMOTE mapping.
     - `inReplyTo` one of our LOCAL objects → comment on that content (replies to comments flatten
       onto the post).
     - author replying in their own ingested thread → comment on the root. Third-party replies in
       remote threads are dropped.
   - **Like** → only if the object resolves to a local Post/Comment with a LOCAL mapping.
   - **Accept** → `acceptCommunityFollow(signer)` first; otherwise every pending outbound follow to
     that actor is accepted (not matched by Follow id). `object` may be a string or an embedded Follow.
   - **Delete** → known actor, target is a REMOTE record authored by them → soft-delete + unmap.
   - **Update** → actor types refresh the shadow profile (`object.id` must equal the actor);
     `Update{Note}` replaces message text only, author-guarded.
   - anything else → `Yii::info`, ignored (Announce, Reject, Dislike, Move, Block, Flag…).
5. `ActivityLog::record('in', …)` for every authenticated activity; failed auth logs `rejected`.

## Outbound flow (all triggers in `Events.php`)

| Trigger | Activity | Delivery |
|---|---|---|
| `Content::changedState` → published Post passing `mayFederate` | `Create{Note}`, `to: Public`, `cc: followers`, attachments as Image/Document | `DeliverActivity` (followers, shared inboxes) |
| `Post::afterSoftDelete` with LOCAL mapping | `Delete{Tombstone}` | `DeliverActivity` |
| `Follow::followCreated` on a shadow user | `Follow` (outbound follow row pending, id `<actor>/follows/<hex>`) | `DeliverToInbox`, personal inbox |
| `Follow::followRemoved` | `Undo{Follow}` (embedded) | `DeliverToInbox` |
| `Like::afterInsert` on remote content | `Like` (LOCAL Like mapping) | `DeliverToInbox` to the author |
| `Like::beforeDelete` | `Undo{Like}` | `DeliverToInbox` |
| `Comment::afterInsert` on remote post/comment | `Create{Note, inReplyTo}` | `DeliverToInbox` to the author |
| `Comment::afterInsert` (top-level) on a local federated post | `Create{Note, inReplyTo}` signed by the commenter | `DeliverActivity(localUserId = post author, signerUserId = commenter)` |
| `Profile::afterUpdate` (name/bio) and `ImageController::afterAction` (avatar/banner) | `Update{Person}` | `DeliverActivity`, only with accepted followers |
| Lemmy subscribe (`CommunitySubscriptionService::provisionOrJoin`) | `Follow` signed by the Space `Group` actor | `DeliverToInbox(signerActorId)` |

`DeliverToInbox::run()`: UrlSafety → `ActivityDelivery::deliver()` (cavage, `(request-target) host date
digest`, keyId `<ap_id>#main-key`). 2xx → delivered; 4xx (incl. 410, 429) → permanent, no retry;
5xx/transport error → throws, queue retries (3 attempts, no custom backoff).

## Lemmy community Spaces (foundation only)

Subscribe (settings form or landing, doc `type == Group`) → `provisionOrJoin()`: existing coupling →
`addMember`; otherwise (subscriber needs `CreatePublicSpace`) in one transaction: `GhostUser::getOrCreate()`, public Space owned by the ghost
(visibility rule skipped: the subscriber's `CreatePublicSpace` permission is checked first instead), enable module, `SpaceCommunity` row (pending),
add subscriber. After commit, `Follow` from the Space `Group` actor. `Accept` from the community flips
`follow_state`. Plans for the rest: `docs/superpowers/plans/2026-07-01-fediverse-lemmy-space-*.md`.

## Activity support matrix

| Type | Inbound | Outbound |
|---|---|---|
| Follow | to a local Person; auto-accept | user → remote Person; Space Group → community |
| Accept | Follow accepted (user follows, community coupling) | reply to inbound Follow |
| Reject | ignored | never |
| Undo | Follow, Like | Follow, Like |
| Create{Note} | followed author's posts; replies to our content; author self-replies | posts, replies to remote, comments on local federated posts |
| Create{Page/Article/Question} | ignored | never |
| Like | on local Post/Comment | on remote post/comment |
| Dislike | ignored | never |
| Announce | **ignored** (no boosts, no Lemmy relay) | never |
| Update{Note} | text only, author-guarded | **never** — post/comment edits don't federate |
| Update{actor} | refreshes shadow profile | `Update{Person}` |
| Delete | ingested posts/comments; actor deletes ignored | post soft-delete; **comment deletes not sent** |
| Mentions / hashtags / CW / emoji | emoji → images, trailing hashtags → Topics | **none** |

## Known gaps and bugs (verified in code)

Fix these when touching the area; don't build on top of them.

1. **No `as:Public` check inbound.** Followers-only posts and DMs from followed accounts are ingested
   as public Posts/comments. Privacy issue; spec §5 required the check.
2. `refreshRemoteActor()` (inbound `Update{Person}`) writes `firstname`/`lastname` instead of
   `activitypub_displayname` and doesn't strip emoji; the lazy `RemoteActorResolver::refresh()` uses
   the current model.
3. Remote `profile_url` and Note `url` are used as link hrefs without an http(s) scheme check.
4. Our Note, comment and activity ids are not dereferenceable (no route) — remotes fetching them get 404.
5. `Reject` is unhandled; `rejected` follow state is never set.
6. `Accept` accepts every pending follow to that actor without matching the Follow id.
7. `RemoteInteractionController` creates the shadow user on GET (viewing the confirm page).
8. Community provisioning doesn't check the global `enabled` switch.
9. 429 is treated as permanent; no backoff; 410 doesn't mark the actor gone.
10. `LocalActor.preferred_username` never changes after creation, but the `activitypub_handle`
    profile field and the settings page use `normalizeHandle(username)` — they can drift.
11. Private keys are stored in plaintext; DNS-rebinding (TOCTOU) between UrlSafety and curl is open;
    lazy keypair generation on unauthenticated GETs is not rate-limited.
12. Inbound Follow is still auto-accepted for a user who became non-discoverable after their
    `LocalActor` was created.
13. Dead code: `DeliveryLog`, `LocalActor.federation_enabled` and counters,
    `FederationObject.in_reply_to_ap_id` / `raw_json`, `RemoteActorResolver::resolve()` /
    `resolveByHandle()`, `CommunitySubscriptionService::subscribe()`,
    `RemoteObjectResolver::resolveRootContent()` (meant for Lemmy plan 2).

## Roadmap (planned, not built)

- Lemmy plan 2 (read ingest: `Announce` handling, `Page` → Post with title), plan 3 (write-back:
  `Create{Page}`, comments/votes to the community), plan 4 (unsubscribe, archive, community images,
  a way for members without the permission to create public Spaces to start a community).
- Boosts both ways; outbound mentions/hashtags/CW; outbound `Update{Note}` and
  comment deletes; retention of unfollowed remote content; backfill on follow; People-directory
  filter for remote users; outbound Space-as-Group; golden-JSON and live interop tests.
- Explicit non-goals in the specs: Mastodon client API/OAuth, JSON-LD processing, multi-domain
  hosting, followers-only/DM semantics (for now).

## Domain blocklist and community Spaces permission

- **Blocked domains** (admin page, one domain per line, subdomains included; setting `blockedDomains`,
  stored normalized: lowercase, punycode). `DomainBlocklist` is read by the inbox (403 before queueing)
  and by `UrlSafety::publicIps()` — the single gate of every outbound fetch and delivery
  (`isSafePublicUrl()`, `FederationHttpClient`), so nothing is fetched from or delivered to a blocked
  domain; `DeliverActivity` also skips blocked inboxes when fanning out. Content, shadow users and
  follows already stored are kept.
- **Creating a community Space** (first subscriber to a Lemmy community) needs the core
  `CreatePublicSpace` permission of the subscribing user (`CommunitySubscriptionService::canProvisionSpace()`);
  joining a community whose Space already exists does not.

## TODO

- Test federation with real Mastodon, GoToSocial and BookWyrm servers: the inbox now requires HTTP
  signatures covering `(request-target)`, `host`, `digest` and `date` or `(created)` (Mastodon signs
  `(request-target) host date digest content-type`), the actor document must be served from its own
  `id` without redirect, and the `keyId` must be one of the actor's keys (unit-tested with mocked
  fetches only; check also behind the real reverse proxy: `host`, path and `Digest` as received).
- No `Announce` handler: boosts, and Lemmy's `Announce{Create{Page}}` from communities, are logged as
  unsupported and ignored.
- RFC 9421 signatures are not verified (draft-cavage only); the inbox answers 401 so a double-knocking
  sender (e.g. Fedify) retries with draft-cavage — check it does against a real Fedify server.
- An actor whose `publicKey` is an array is authenticated, but `resolveFromDocument()` stores
  `publicKey.publicKeyPem` only and refuses such an actor (no shadow user is created).
- Real-server tests of the other changes of the security review:
  - outbound requests pinned to the resolved IPs (`CURLOPT_RESOLVE`) from the production network and
    proxy, for the signed GETs, the deliveries and the media fetches;
  - a `Create{Note}` whose object id is on another host than its actor is now dropped: check it does not
    drop legitimate Mastodon (relays, `Announce`d notes arrive as `Announce`, not `Create`) or Lemmy
    activities;
  - remote replies and likes are only accepted on content that is still published and public;
  - the outbox lists only published, public posts (Mastodon backfill of a profile);
  - the 1 MB limit on inbound activities and the 300 requests/min limit per IP behind the real proxy.
- Test the domain blocklist against a real server: a blocked server's deliveries get 403 (Mastodon
  retries, then gives up), nothing is sent to it, and unblocking resumes the federation.
- Test joining a Lemmy community as a user without the permission to create public Spaces (message), and
  as one with it.
