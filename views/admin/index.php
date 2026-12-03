<?php

use humhub\helpers\Html;
use humhub\modules\activitypub\models\ConfigureForm;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\ContentCard;
use humhub\widgets\form\ActiveForm;

/* @var $this \humhub\components\View */
/* @var $model ConfigureForm */
/* @var $stats array */
?>
<?php ContentCard::begin(['title' => Yii::t('ActivitypubModule.base', 'Settings')]) ?>
        <?php if (!$model->isGuestAccessEnabled()) : ?>
            <div class="alert alert-warning">
                <?= Yii::t('ActivitypubModule.base', 'Guest access is currently disabled. Federation only publishes content that is visible to guests, so nothing will be federated until you enable guest access in the user settings.'); ?>
            </div>
        <?php endif; ?>

        <?php $form = ActiveForm::begin(); ?>
            <?= $form->field($model, 'enabled')->checkbox(); ?>
            <?= $form->field($model, 'activityLogEnabled')->checkbox(); ?>
            <?= $form->field($model, 'remoteUserGroupId')
                ->dropDownList($model->getGroupOptions(), ['prompt' => Yii::t('ActivitypubModule.base', '(none)')])
                ->hint(Yii::t('ActivitypubModule.base', 'Federated (remote) users are added to this group, so the People directory can be filtered by local vs. remote.')); ?>
            <?= $form->field($model, 'blockedDomains')
                ->textarea(['rows' => 6, 'placeholder' => 'example.com'])
                ->hint(Yii::t('ActivitypubModule.base', 'One domain per line. Nothing is accepted from, fetched from or delivered to these servers and their subdomains. Content already received is kept.')); ?>
            <?= Button::save()->submit(); ?>
        <?php ActiveForm::end(); ?>
<?php ContentCard::end() ?>

<?php ContentCard::begin(['title' => Yii::t('ActivitypubModule.base', 'Statistics')]) ?>
        <table class="table table-sm mb-0">
            <?php foreach ($stats as $label => $value) : ?>
                <tr>
                    <th style="width:55%;"><?= Html::encode((string) $label); ?></th>
                    <td><?= Html::encode((string) $value); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
<?php ContentCard::end() ?>
