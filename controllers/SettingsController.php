<?php

namespace humhub\modules\activitypub\controllers;

use humhub\components\Controller;
use humhub\modules\activitypub\models\FederationFollow;
use humhub\modules\activitypub\models\RemoteActor;
use humhub\modules\activitypub\services\CommunityResolver;
use humhub\modules\activitypub\services\CommunitySubscriptionService;
use humhub\modules\activitypub\services\DiscoveryPolicy;
use humhub\modules\activitypub\services\FederationUrl;
use humhub\modules\activitypub\services\RemoteActorResolver;
use humhub\modules\activitypub\services\UrlSafety;
use humhub\modules\user\models\User;
use Yii;

/**
 * Consolidated per-user Fediverse settings (User → Settings → Fediverse):
 * identity/handle, publish opt-in, follow remote accounts, and the following list.
 */
class SettingsController extends Controller
{
    public function init()
    {
        parent::init();
        // Render inside the account-settings layout (left settings sidebar).
        $this->subLayout = '@humhub/modules/user/views/account/_layout';
    }

    protected function getAccessRules()
    {
        return [['login']];
    }

    public function actionIndex()
    {
        $user = Yii::$app->user->getIdentity();
        $settings = Yii::$app->getModule('activitypub')->settings->contentContainer($user);

        $follows = FederationFollow::find()
            ->where([
                'local_user_id' => $user->id,
                'direction' => FederationFollow::DIRECTION_OUTBOUND,
            ])
            ->andWhere(['!=', 'state', FederationFollow::STATE_REJECTED])
            ->with('remoteActor')
            ->orderBy(['id' => SORT_DESC])
            ->all();

        return $this->render('index', [
            'handle' => '@' . FederationUrl::normalizeHandle($user->username) . '@' . FederationUrl::domain(),
            'actorUrl' => FederationUrl::actorUrl($user->guid),
            'discoverable' => DiscoveryPolicy::isDiscoverable($user),
            'discoverabilityError' => DiscoveryPolicy::discoverabilityError($user),
            'publishEnabled' => (bool) $settings->get('federationEnabled', false),
            'follows' => $follows,
            'canCreateCommunitySpace' => CommunitySubscriptionService::canProvisionSpace($user),
        ]);
    }

    public function actionPublish()
    {
        $this->forcePostRequest();
        $user = Yii::$app->user->getIdentity();
        $settings = Yii::$app->getModule('activitypub')->settings->contentContainer($user);
        $settings->set('federationEnabled', Yii::$app->request->post('federationEnabled') ? 1 : 0);
        $this->view->saved();
        return $this->redirect(['index']);
    }

    public function actionFollow()
    {
        $this->forcePostRequest();
        $user = Yii::$app->user->getIdentity();
        $handle = (string) Yii::$app->request->post('handle', '');
        try {
            // Resolve the handle to its actor document WITHOUT persisting anything,
            // so we can branch on the actor type before creating a shadow user.
            $resolver = new RemoteActorResolver();
            $wf = CommunityResolver::webfingerUrl($handle);
            if ($wf === '' || !UrlSafety::isSafePublicUrl($wf)) {
                throw new \RuntimeException(Yii::t('ActivitypubModule.base', 'Invalid handle: {handle}', ['handle' => $handle]));
            }
            $actorUrl = $resolver->webfingerActorUrl($wf);
            $doc = $resolver->fetchActorDocument($actorUrl);

            // A Lemmy-family community (Group) → provision/join its mirror Space.
            // No shadow user is created; the Space's own Group actor sends the
            // Follow, so the user does NOT need to be discoverable to subscribe.
            if (($doc['type'] ?? '') === 'Group') {
                $space = (new CommunitySubscriptionService())
                    ->provisionOrJoin($user, $doc, (string) ($doc['id'] ?? $actorUrl), $handle);
                $this->view->success(Yii::t('ActivitypubModule.base', 'Joined the community space “{name}”.', ['name' => $space->name]));
                return $this->redirect($space->getUrl());
            }

            // A person (or other actor) → follow it as this user. This publishes an
            // outbound Follow from the user's own actor, so require discoverability.
            $discoverabilityError = DiscoveryPolicy::discoverabilityError($user);
            if ($discoverabilityError !== null) {
                $this->view->error($discoverabilityError);
                return $this->redirect(['index']);
            }
            $remote = $resolver->resolveFromDocument($actorUrl, $doc);
            $shadow = User::findOne($remote->user_id);
            if ($shadow !== null) {
                $shadow->follow($user->id); // fires Follow::EVENT_FOLLOWING_CREATED → outbound Follow
                $this->view->success(Yii::t('ActivitypubModule.base', 'Now following {handle}.', ['handle' => $remote->handle]));
            }
        } catch (\Throwable $e) {
            $this->view->error(Yii::t('ActivitypubModule.base', 'Could not resolve that account: {msg}', ['msg' => $e->getMessage()]));
        }
        return $this->redirect(['index']);
    }

    public function actionUnfollow()
    {
        $this->forcePostRequest();
        $user = Yii::$app->user->getIdentity();
        $remote = RemoteActor::findOne((int) Yii::$app->request->post('remoteActorId', 0));
        if ($remote !== null) {
            $shadow = User::findOne($remote->user_id);
            if ($shadow !== null) {
                $shadow->unfollow($user->id); // fires followRemoved → outbound Undo{Follow}
                $this->view->success(Yii::t('ActivitypubModule.base', 'Unfollowed {handle}.', ['handle' => $remote->handle]));
            }
        }
        return $this->redirect(['index']);
    }
}
