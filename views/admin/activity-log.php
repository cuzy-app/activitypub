<?php

use humhub\modules\activitypub\widgets\ActivityLogTable;

/* @var $this \humhub\components\View */
/* @var $enabled bool */
?>
<?php if (!$enabled) : ?>
    <div class="alert alert-info mb-0"><?= Yii::t('ActivitypubModule.base', 'Activity logging is disabled. Enable it in the ActivityPub settings to start recording.'); ?></div>
<?php endif; ?>

<?= ActivityLogTable::widget([
    'title' => Yii::t('ActivitypubModule.base', 'Federation activity log'),
]) ?>
