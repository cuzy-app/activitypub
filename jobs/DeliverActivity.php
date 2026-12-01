<?php

namespace humhub\modules\activitypub\jobs;

use humhub\modules\activitypub\models\FederationFollow;
use humhub\modules\activitypub\models\LocalActor;
use humhub\modules\activitypub\services\DomainBlocklist;
use humhub\modules\queue\ActiveJob;
use Yii;

/**
 * Delivers a pre-built activity (signed by the local user's key) to every
 * accepted remote follower of that user. Each follower's personal inbox is
 * used; shared inboxes are de-duplicated to avoid double delivery.
 */
class DeliverActivity extends ActiveJob
{
    public int $localUserId = 0;
    public int $signerUserId = 0;
    public string $activityJson = '';

    public function run()
    {
        // The signer may differ from the follower-set owner (e.g. user B replies on
        // user A's post → sign as B, but fan out to A's followers).
        $signerUserId = $this->signerUserId ?: $this->localUserId;
        $signer = LocalActor::findOne(['user_id' => $signerUserId]);
        $activity = json_decode($this->activityJson, true);
        if ($signer === null || !is_array($activity)) {
            return;
        }

        $follows = FederationFollow::find()
            ->where([
                'local_user_id' => $this->localUserId,
                'direction' => FederationFollow::DIRECTION_INBOUND,
                'state' => FederationFollow::STATE_ACCEPTED,
            ])
            ->with('remoteActor') // eager-load to avoid an N+1 RemoteActor query per follower
            ->all();

        // Fan out via one retryable per-inbox job each (de-duplicated by inbox), so a
        // retry only re-hits the failed inbox, never the whole follower set.
        $sentInboxes = [];
        foreach ($follows as $follow) {
            $remote = $follow->remoteActor;
            if ($remote === null) {
                continue;
            }
            // Prefer the shared inbox for fan-out, de-duplicated; else the personal inbox.
            $inbox = $remote->shared_inbox_url ?: $remote->inbox_url;
            if ($inbox === null || $inbox === '' || isset($sentInboxes[$inbox]) || DomainBlocklist::isBlockedUrl($inbox)) {
                continue;
            }
            $sentInboxes[$inbox] = true;
            Yii::$app->queue->push(new DeliverToInbox([
                'signerUserId' => $signerUserId,
                'inboxUrl' => $inbox,
                'activityJson' => $this->activityJson,
            ]));
        }
    }
}
