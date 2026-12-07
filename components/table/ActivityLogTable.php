<?php

namespace humhub\modules\activitypub\components\table;

use humhub\components\listing\FilterableList;
use humhub\components\table\ColumnDefinition;
use humhub\components\table\DataTable;
use humhub\components\table\RowAction;
use humhub\modules\activitypub\models\ActivityLogEntry;
use Yii;

/**
 * The federation activity log (Administration › ActivityPub › Federation activity log, `widgets\ActivityLogTable`,
 * rows from `GET /api/v2/activitypub/activity-log`): the activity type with its actor or target, the direction,
 * the status (with the note as an optional column) and when, with the dialog showing the raw body.
 *
 * Created through the DI container, so a module may replace it or change columns and actions on
 * {@see self::EVENT_INIT}.
 */
class ActivityLogTable extends DataTable
{
    /**
     * @inheritdoc
     */
    protected function createList(): FilterableList
    {
        return new ActivityLogList();
    }

    /**
     * @inheritdoc
     */
    protected function columns(): array
    {
        return [
            new ColumnDefinition('type', ColumnDefinition::TYPE_MAIN, Yii::t('ActivitypubModule.base', 'Type'), sort: 'type', sortOrder: 100),
            new ColumnDefinition('direction', ColumnDefinition::TYPE_BADGE, Yii::t('ActivitypubModule.base', 'Direction'), priority: 2, filter: 'direction', sortOrder: 200, narrow: true),
            new ColumnDefinition('status', ColumnDefinition::TYPE_BADGE, Yii::t('ActivitypubModule.base', 'Status'), priority: 1, sort: 'status', filter: 'status', sortOrder: 300, narrow: true),
            new ColumnDefinition('note', ColumnDefinition::TYPE_TEXT, Yii::t('ActivitypubModule.base', 'Note'), priority: 4, sortOrder: 400, visible: false),
            new ColumnDefinition('createdAt', ColumnDefinition::TYPE_DATE, Yii::t('ActivitypubModule.base', 'Time'), priority: 3, sort: 'createdAt', sortOrder: 500),
        ];
    }

    /**
     * @inheritdoc
     */
    protected function actions(): array
    {
        return [
            new RowAction(
                'view',
                Yii::t('ActivitypubModule.base', 'View'),
                RowAction::KIND_MODAL,
                static fn(ActivityLogEntry $entry) => ['/activitypub/admin/activity-log-entry', 'id' => $entry->id],
                icon: 'eye',
                sortOrder: 100,
            ),
        ];
    }

    /**
     * @inheritdoc
     */
    protected function cells($model): array
    {
        /** @var ActivityLogEntry $model */
        return [
            'type' => [
                'text' => (string) ($model->activity_type ?? '—'),
                'subtitle' => (string) $model->actor_uri,
                'icon' => $model->direction === ActivityLogEntry::DIRECTION_IN ? 'download' : 'upload',
            ],
            'direction' => [[
                'text' => ActivityLogEntry::getDirectionLabels()[$model->direction] ?? $model->direction,
                'value' => $model->direction,
            ]],
            'status' => [[
                'text' => ActivityLogEntry::getStatusLabels()[$model->status] ?? $model->status,
                'value' => $model->status,
                'tone' => ActivityLogEntry::getStatusTones()[$model->status] ?? null,
            ]],
            'note' => $model->note ? ['text' => $model->note, 'title' => $model->note] : null,
            'createdAt' => [
                'value' => Yii::$app->formatter->asDatetime($model->created_at, 'php:c'),
                'text' => Yii::$app->formatter->asDatetime($model->created_at, 'short'),
                'title' => Yii::$app->formatter->asDatetime($model->created_at),
            ],
        ];
    }

    /**
     * System administrators only, as the module's administration (`controllers\AdminController`): the log holds
     * the raw federated activities.
     */
    public function canAccess(): bool
    {
        return Yii::$app->user->isAdmin();
    }
}
