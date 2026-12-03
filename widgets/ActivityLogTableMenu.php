<?php

namespace humhub\modules\activitypub\widgets;

use humhub\widgets\menu\DropdownMenu;
use humhub\widgets\menu\MenuLink;
use Yii;

/**
 * The ⋮ menu of the federation activity log ({@see ActivityLogTable}): clearing the log.
 */
class ActivityLogTableMenu extends DropdownMenu
{
    /**
     * @inheritdoc
     */
    public $id = 'activitypub-activity-log-menu';

    /**
     * @inheritdoc
     */
    public function init()
    {
        $this->addEntry(new MenuLink([
            'id' => 'clear',
            'label' => Yii::t('ActivitypubModule.base', 'Clear log'),
            'url' => ['/activitypub/admin/clear-activity-log'],
            'icon' => 'trash',
            'sortOrder' => 100,
            'htmlOptions' => [
                'class' => 'dropdown-item-danger',
                'data-action-method' => 'POST',
                'data-action-confirm' => Yii::t('ActivitypubModule.base', 'Delete all entries of the federation activity log?'),
            ],
        ]));

        parent::init();
    }
}
