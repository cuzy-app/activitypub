<?php

use humhub\helpers\Html;
use humhub\modules\activitypub\models\ActivityLogEntry;
use humhub\widgets\modal\Modal;
use humhub\widgets\modal\ModalButton;

/* @var $this \humhub\components\View */
/* @var $entry ActivityLogEntry */
?>
<?php Modal::beginDialog([
    'title' => Html::encode((string) ($entry->activity_type ?? Yii::t('ActivitypubModule.base', 'Activity'))),
    'size' => Modal::SIZE_LARGE,
    'footer' => ModalButton::cancel(Yii::t('base', 'Close')),
]) ?>
    <dl class="row">
        <dt class="col-sm-3"><?= Yii::t('ActivitypubModule.base', 'Time'); ?></dt>
        <dd class="col-sm-9"><?= Html::encode(Yii::$app->formatter->asDatetime($entry->created_at)); ?></dd>
        <dt class="col-sm-3"><?= Yii::t('ActivitypubModule.base', 'Direction'); ?></dt>
        <dd class="col-sm-9"><?= Html::encode(ActivityLogEntry::getDirectionLabels()[$entry->direction] ?? $entry->direction); ?></dd>
        <dt class="col-sm-3"><?= Yii::t('ActivitypubModule.base', 'Actor / target'); ?></dt>
        <dd class="col-sm-9 text-break"><?= Html::encode((string) $entry->actor_uri); ?></dd>
        <dt class="col-sm-3"><?= Yii::t('ActivitypubModule.base', 'Status'); ?></dt>
        <dd class="col-sm-9">
            <?= Html::encode(ActivityLogEntry::getStatusLabels()[$entry->status] ?? $entry->status); ?>
            <?php if ($entry->note) : ?><br><span class="small text-body-secondary"><?= Html::encode($entry->note); ?></span><?php endif; ?>
        </dd>
    </dl>
    <?php if ($entry->body) : ?>
        <pre class="bg-body-tertiary p-2 rounded text-break mb-0" style="max-height: 60vh; overflow: auto; white-space: pre-wrap;"><?= Html::encode($entry->body); ?></pre>
    <?php else : ?>
        <p class="text-body-secondary mb-0"><?= Yii::t('ActivitypubModule.base', 'No body recorded.'); ?></p>
    <?php endif; ?>
<?php Modal::endDialog() ?>
