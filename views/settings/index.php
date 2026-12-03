<?php

use humhub\helpers\Html;
use humhub\modules\activitypub\models\FederationFollow;
use humhub\widgets\bootstrap\Badge;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\ContentCard;
use humhub\widgets\PageHeader;

/* @var $this \humhub\components\View */
/* @var $handle string */
/* @var $actorUrl string */
/* @var $discoverable bool */
/* @var $discoverabilityError ?string */
/* @var $publishEnabled bool */
/* @var $follows FederationFollow[] */
/* @var $canCreateCommunitySpace bool */
?>
<div class="d-flex flex-column gap-3">
    <?= PageHeader::title(Yii::t('ActivitypubModule.base', 'Fediverse')) ?>

    <?php ContentCard::begin(['title' => Yii::t('ActivitypubModule.base', 'Your Fediverse handle')]) ?>
        <p><?= Yii::t('ActivitypubModule.base', 'People on Mastodon and other Fediverse servers can search for this handle to follow you:'); ?></p>
        <p><code><?= Html::encode($handle); ?></code></p>
        <p><?= Html::a(Yii::t('ActivitypubModule.base', 'View your federation profile'), $actorUrl, ['target' => '_blank', 'rel' => 'noopener']); ?></p>
        <?php if ($discoverable) : ?>
            <div class="alert alert-success mb-0"><?= Yii::t('ActivitypubModule.base', 'Your profile is discoverable — remote users can follow you.'); ?></div>
        <?php else : ?>
            <div class="alert alert-warning mb-0">
                <?= Yii::t('ActivitypubModule.base', 'Your profile is not yet discoverable, so remote users cannot follow you.'); ?>
                <?= Html::encode((string) $discoverabilityError); ?>
            </div>
        <?php endif; ?>
    <?php ContentCard::end() ?>

    <?php ContentCard::begin([
        'title' => Yii::t('ActivitypubModule.base', 'Publish your posts'),
        'description' => Html::encode(Yii::t('ActivitypubModule.base', 'When enabled, your public profile posts are delivered to your Fediverse followers.')),
    ]) ?>
        <div class="alert alert-info">
            <?= Yii::t('ActivitypubModule.base', 'Heads-up: liking or commenting on federated content is also sent to the Fediverse — your like or reply is delivered to the remote author and their server, and is publicly visible there.'); ?>
        </div>
        <?= Html::beginForm(['publish']); ?>
            <div class="form-check mb-3">
                <?= Html::checkbox('federationEnabled', $publishEnabled, ['id' => 'activitypub-federation-enabled', 'class' => 'form-check-input']); ?>
                <label class="form-check-label" for="activitypub-federation-enabled">
                    <?= Yii::t('ActivitypubModule.base', 'Publish my public posts to the Fediverse'); ?>
                </label>
            </div>
            <?= Button::primary(Yii::t('ActivitypubModule.base', 'Save'))->submit(); ?>
        <?= Html::endForm(); ?>
    <?php ContentCard::end() ?>

    <?php ContentCard::begin([
        'title' => Yii::t('ActivitypubModule.base', 'Follow a Fediverse account or community'),
        'description' => Html::encode(Yii::t('ActivitypubModule.base', 'Enter a person like {person} — their public posts appear in your dashboard — or a Lemmy community like {community} to join its mirrored Space.', ['person' => '@user@mastodon.social', 'community' => '!community@lemmy.world'])),
    ]) ?>
        <?php if (!$canCreateCommunitySpace) : ?>
            <div class="alert alert-info">
                <?= Yii::t('ActivitypubModule.base', 'You can only join a community that someone has already joined here: the first member creates its public Space, which requires the permission to create public Spaces.'); ?>
            </div>
        <?php endif; ?>
        <?= Html::beginForm(['follow']); ?>
            <div class="mb-3">
                <label class="form-label" for="activitypub-follow-handle"><?= Yii::t('ActivitypubModule.base', 'Fediverse handle'); ?></label>
                <?= Html::textInput('handle', '', ['id' => 'activitypub-follow-handle', 'class' => 'form-control', 'placeholder' => '@user@domain or !community@domain']); ?>
            </div>
            <?= Button::primary(Yii::t('ActivitypubModule.base', 'Follow'))->submit(); ?>
        <?= Html::endForm(); ?>
    <?php ContentCard::end() ?>

    <?php ContentCard::begin(['title' => Yii::t('ActivitypubModule.base', 'Accounts you follow')]) ?>
        <?php if (empty($follows)) : ?>
            <p class="text-body-secondary mb-0"><?= Yii::t('ActivitypubModule.base', 'You are not following any Fediverse accounts yet.'); ?></p>
        <?php else : ?>
            <ul class="list-group">
                <?php foreach ($follows as $follow) : ?>
                    <?php $remote = $follow->remoteActor; ?>
                    <?php if ($remote === null) {
                        continue;
                    } ?>
                    <li class="list-group-item d-flex align-items-center gap-2">
                        <code>@<?= Html::encode($remote->handle); ?></code>
                        <?php if ($follow->state === FederationFollow::STATE_PENDING) : ?>
                            <?= Badge::warning(Yii::t('ActivitypubModule.base', 'pending')); ?>
                        <?php else : ?>
                            <?= Badge::success(Yii::t('ActivitypubModule.base', 'following')); ?>
                        <?php endif; ?>
                        <?= Html::beginForm(['unfollow'], 'post', ['class' => 'ms-auto']); ?>
                            <?= Html::hiddenInput('remoteActorId', $remote->id); ?>
                            <?= Button::danger(Yii::t('ActivitypubModule.base', 'Unfollow'))->sm()->submit(); ?>
                        <?= Html::endForm(); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php ContentCard::end() ?>
</div>
