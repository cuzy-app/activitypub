<?php

use humhub\helpers\Html;

/* @var $url string */
/* @var $likes int|null */
/* @var $shares int|null */

$parts = [];
if ($likes !== null) {
    $parts[] = Html::encode(Yii::t('ActivitypubModule.base', 'Federated Likes ({n})', ['n' => Yii::$app->formatter->asInteger($likes)]));
}
if ($shares !== null) {
    $parts[] = Html::encode(Yii::t('ActivitypubModule.base', 'Federated Boosts ({n})', ['n' => Yii::$app->formatter->asInteger($shares)]));
}
$parts[] = Html::a(Yii::t('ActivitypubModule.base', 'Open original') . ' ↗', $url, ['target' => '_blank', 'rel' => 'noopener']);
?>
<span class="text-body-secondary small"><?= implode(' &middot; ', $parts); ?></span>
