<?php

namespace humhub\modules\activitypub\controllers;

use humhub\components\Controller;
use humhub\modules\activitypub\jobs\ProcessInboxActivity;
use humhub\modules\activitypub\services\DiscoveryPolicy;
use humhub\modules\activitypub\services\DomainBlocklist;
use humhub\modules\activitypub\services\FederationUrl;
use humhub\modules\activitypub\services\SignatureService;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\Response;

class InboxController extends Controller
{
    /** Public, unauthenticated, machine-to-machine endpoint. */
    public $access = null;
    public $enableCsrfValidation = false;

    /** Upper bound for an inbound activity (it is stored in the queue before being verified). */
    private const MAX_BODY_BYTES = 1048576;

    public function beforeAction($action)
    {
        Yii::$app->user->enableSession = false;
        return parent::beforeAction($action);
    }

    /** POST /activitypub/inbox (shared inbox) */
    public function actionShared()
    {
        return $this->accept(null);
    }

    /** POST /activitypub/actor/<guid>/inbox (per-user inbox) */
    public function actionUser($guid)
    {
        return $this->accept($guid);
    }

    private function accept(?string $targetGuid): Response
    {
        if (!DiscoveryPolicy::isGloballyEnabled()) {
            throw new BadRequestHttpException('Federation disabled');
        }

        // DoS backstop: cap inbox POSTs per source IP in a fixed 1-minute window
        // (the time bucket in the key makes it reset every minute regardless of
        // load). Generous — Mastodon backs off and retries on 429. Soft backstop
        // only: keyed on getUserIP() (depends on trusted-proxy config) and per
        // egress IP, so it is not a hard DoS control.
        $rlKey = 'activitypub.inbox.rl.' . md5((string) Yii::$app->request->getUserIP()) . '.' . (int) floor(time() / 60);
        $hits = (int) Yii::$app->cache->get($rlKey);
        if ($hits >= 300) {
            Yii::$app->response->statusCode = 429;
            Yii::$app->response->headers->set('Retry-After', '60');
            Yii::$app->response->format = Response::FORMAT_RAW;
            return Yii::$app->response;
        }
        Yii::$app->cache->set($rlKey, $hits + 1, 120);

        $rawBody = Yii::$app->request->getRawBody();
        $signature = Yii::$app->request->headers->get('signature');
        if ($rawBody === '' || $signature === null) {
            throw new BadRequestHttpException('Missing body or signature');
        }
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'Activity too large');
        }

        // Only draft-cavage signatures (with a keyId) are verified. Anything else (e.g. RFC 9421
        // `Signature-Input`) gets a 401 instead of a 202, so the sender retries with draft-cavage
        // rather than believing a delivery the job would drop.
        $keyId = SignatureService::parseSignatureHeader($signature)['keyId'] ?? null;
        if ($keyId === null || $keyId === '') {
            Yii::$app->response->statusCode = 401;
            Yii::$app->response->format = Response::FORMAT_RAW;
            return Yii::$app->response;
        }

        // Blocked domains are refused before queueing (nothing is verified or fetched for them). This
        // looks at the unverified keyId and actor, which is enough: an activity that claims one of
        // them is not wanted, and one that lies about both is dropped by the job's authentication.
        $activity = json_decode($rawBody, true);
        $actor = is_array($activity) ? ($activity['actor'] ?? null) : null;
        $actorId = is_array($actor) ? ($actor['id'] ?? null) : $actor;
        if (DomainBlocklist::isBlockedUrl($keyId) || DomainBlocklist::isBlockedUrl(is_string($actorId) ? $actorId : null)) {
            throw new ForbiddenHttpException('Blocked domain');
        }

        // Capture ALL request headers (lowercased) so the verifier can reconstruct
        // the signing string for whatever set the remote signed. Respond fast,
        // do the work in the job.
        $headers = [];
        foreach (Yii::$app->request->headers->toArray() as $name => $values) {
            $headers[strtolower($name)] = is_array($values) ? (string) end($values) : (string) $values;
        }
        // Yii's header collection does not expose some headers under some SAPIs
        // (e.g. Host under FrankenPHP; Content-Type/Length arrive as CONTENT_* server
        // vars), but remotes sign them. Fill them from the server vars, which hold
        // exactly the values the request carried.
        foreach (['host' => 'HTTP_HOST', 'content-type' => 'CONTENT_TYPE', 'content-length' => 'CONTENT_LENGTH'] as $name => $var) {
            if (empty($headers[$name]) && !empty($_SERVER[$var])) {
                $headers[$name] = (string) $_SERVER[$var];
            }
        }

        Yii::$app->queue->push(new ProcessInboxActivity([
            'rawBody' => $rawBody,
            'headers' => $headers,
            'requestPath' => Yii::$app->request->getUrl(),
            // The path the remote signed, from our base URL (a proxy may rewrite the received one).
            'canonicalPath' => FederationUrl::canonicalRequestPath(Yii::$app->request->getPathInfo(), Yii::$app->request->getQueryString()),
            'targetGuid' => $targetGuid,
        ]));

        Yii::$app->response->statusCode = 202; // Accepted
        Yii::$app->response->format = Response::FORMAT_RAW;
        return Yii::$app->response;
    }
}
