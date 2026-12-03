<?php

use humhub\components\View;
use humhub\modules\activitypub\widgets\AdminMenu;
use humhub\widgets\PageHeader;

/**
 * The module's pages in the administration (`$subLayout` of AdminController):
 * the page header with the module's tabs, then the content cards of the view.
 *
 * @var $this View
 * @var $content string
 */
?>
<?php $this->beginContent('@admin/views/layouts/main.php') ?>
<div class="d-flex flex-column gap-3">
    <?= PageHeader::title(Yii::t('ActivitypubModule.base', 'ActivityPub'))->tabs(AdminMenu::class) ?>
    <?= $content ?>
</div>
<?php $this->endContent() ?>
