<?php

use humhub\helpers\Html;
use humhub\modules\activitypub\services\UrlSafety;
use humhub\widgets\SidebarCard;

/* @var $remote \humhub\modules\activitypub\models\RemoteActor */

$url = UrlSafety::httpUrlOrNull($remote->profile_url) ?? UrlSafety::httpUrlOrNull($remote->ap_id) ?? '#';
?>
<?php SidebarCard::begin([
    'title' => Yii::t('ActivitypubModule.base', 'Remote account'),
    'options' => ['id' => 'activitypub-remote-account'],
]) ?>
        <p><?= Yii::t('ActivitypubModule.base', 'This is a profile from the Fediverse, mirrored here. The full profile lives on its home server.'); ?></p>
        <p class="text-break">
            <strong><?= Html::a(Html::encode('@' . $remote->handle), $url, ['target' => '_blank', 'rel' => 'noopener']); ?></strong>
        </p>
        <p>
            <?= Html::a(Yii::t('ActivitypubModule.base', 'View full profile') . ' ↗', $url, [
                'target' => '_blank',
                'rel' => 'noopener',
                'class' => 'btn btn-light btn-sm',
                'style' => 'white-space:normal;max-width:100%;',
            ]); ?>
        </p>
        <?php if ($remote->followers_count !== null || $remote->following_count !== null) : ?>
            <hr>
            <small class="text-body-secondary">
                <?php if ($remote->followers_count !== null) : ?>
                    <?= Yii::t('ActivitypubModule.base', '{n} followers', ['n' => Yii::$app->formatter->asInteger($remote->followers_count)]); ?>
                <?php endif; ?>
                <?php if ($remote->following_count !== null) : ?>
                    &middot; <?= Yii::t('ActivitypubModule.base', '{n} following', ['n' => Yii::$app->formatter->asInteger($remote->following_count)]); ?>
                <?php endif; ?>
            </small>
        <?php endif; ?>
<?php SidebarCard::end() ?>
