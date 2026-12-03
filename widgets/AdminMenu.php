<?php

namespace humhub\modules\activitypub\widgets;

use humhub\helpers\ControllerHelper;
use humhub\widgets\menu\MenuLink;
use humhub\widgets\menu\PillTabs;
use Yii;

/**
 * The tabs of the module's page header in the administration (see `views/layouts/admin.php`).
 */
class AdminMenu extends PillTabs
{
    /**
     * @inheritdoc
     */
    public function init()
    {
        $this->addEntry(new MenuLink([
            'label' => Yii::t('ActivitypubModule.base', 'Settings'),
            'url' => ['/activitypub/admin/index'],
            'sortOrder' => 100,
            'isActive' => ControllerHelper::isActivePath('activitypub', 'admin', 'index'),
        ]));

        $this->addEntry(new MenuLink([
            'label' => Yii::t('ActivitypubModule.base', 'Federation activity log'),
            'url' => ['/activitypub/admin/activity-log'],
            'sortOrder' => 200,
            'isActive' => ControllerHelper::isActivePath('activitypub', 'admin', 'activity-log'),
        ]));

        parent::init();
    }
}
