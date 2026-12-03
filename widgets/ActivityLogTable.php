<?php

namespace humhub\modules\activitypub\widgets;

use humhub\components\table\DataTable;
use humhub\modules\activitypub\components\table\ActivityLogTable as ActivityLogTableDefinition;
use humhub\widgets\DataTableWidget;
use humhub\widgets\menu\DropdownMenu;
use Yii;

/**
 * The federation activity log (Administration › ActivityPub) as a `<data-table>` island
 * ({@see ActivityLogTableDefinition}), with the rows' endpoint `GET /api/v2/activitypub/activity-log` and
 * "Clear log" in its ⋮ menu.
 */
class ActivityLogTable extends DataTableWidget
{
    public const TABLE_ID = 'activitypub-activity-log';

    /**
     * @inheritdoc
     */
    public string $tableId = self::TABLE_ID;

    /**
     * @inheritdoc
     */
    protected function createTable(): DataTable
    {
        return Yii::createObject(ActivityLogTableDefinition::class);
    }

    /**
     * @inheritdoc
     */
    protected function getUrl(): string|array
    {
        return ['/activitypub/api/activity-log/index'];
    }

    /**
     * @inheritdoc
     */
    protected function getLabel(): string
    {
        return Yii::t('ActivitypubModule.base', 'Federation activity log');
    }

    /**
     * @inheritdoc
     */
    protected function getCountLabels(): array
    {
        return [
            'one' => Yii::t('ActivitypubModule.base', '{count} activity'),
            'other' => Yii::t('ActivitypubModule.base', '{count} activities'),
            'range' => Yii::t('ActivitypubModule.base', '{from}–{to} of {total} activities'),
        ];
    }

    /**
     * @inheritdoc
     */
    protected function getHeaderMenu(): ?DropdownMenu
    {
        return new ActivityLogTableMenu();
    }
}
