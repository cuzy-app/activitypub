<?php

namespace humhub\modules\activitypub\controllers\api;

use humhub\components\api\DataTableController;
use humhub\components\table\DataTable;
use humhub\modules\activitypub\components\table\ActivityLogTable;
use Yii;

/**
 * The federation activity log as rows of the module's administration table ({@see ActivityLogTable}):
 * `GET api/v2/activitypub/activity-log` answers one page of them. For system administrators
 * ({@see ActivityLogTable::canAccess()}).
 */
class ActivityLogController extends DataTableController
{
    /**
     * @inheritdoc
     */
    protected bool $administration = true;

    /**
     * @inheritdoc
     */
    protected function createTable(): DataTable
    {
        return Yii::createObject(ActivityLogTable::class);
    }
}
