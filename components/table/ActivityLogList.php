<?php

namespace humhub\modules\activitypub\components\table;

use humhub\components\listing\FilterableList;
use humhub\components\listing\filters\DateRangeFilter;
use humhub\components\listing\filters\EnumFilter;
use humhub\components\listing\filters\SearchFilter;
use humhub\components\listing\ListBuilder;
use humhub\components\listing\ListContext;
use humhub\components\listing\QueryListBuilder;
use humhub\modules\activitypub\models\ActivityLogEntry;
use Yii;

/**
 * The federation activity log of the administration's table ({@see ActivityLogTable},
 * `GET /api/v2/activitypub/activity-log`), narrowed by a search (`q`: activity type, actor/target or note),
 * the `direction` and the `status`, in the order of a column (`sort`: `type`, `status`, `createdAt`, each also
 * descending with a leading `-`; without, the newest first).
 */
class ActivityLogList extends FilterableList
{
    private const SORT_COLUMNS = [
        'type' => ['activitypub_activity_log.activity_type'],
        'status' => ['activitypub_activity_log.status'],
        'createdAt' => ['activitypub_activity_log.id'], // in insertion order, by the primary key
    ];

    /**
     * @inheritdoc
     */
    protected function filters(): array
    {
        return [
            new SearchFilter(
                'q',
                apply: static fn(QueryListBuilder $list, string $keywords) => $list->query()->andWhere(['or',
                    ['like', 'activitypub_activity_log.activity_type', $keywords],
                    ['like', 'activitypub_activity_log.actor_uri', $keywords],
                    ['like', 'activitypub_activity_log.note', $keywords],
                ]),
                definition: [
                    'label' => Yii::t('ActivitypubModule.base', 'Search'),
                    'placeholder' => Yii::t('ActivitypubModule.base', 'Search by type, actor or target'),
                    'sortOrder' => 100,
                ],
                maxLength: 255,
            ),
            new EnumFilter(
                'direction',
                values: ActivityLogEntry::getDirectionLabels(),
                apply: static fn(QueryListBuilder $list, string $direction) => $list->query()->andWhere(['activitypub_activity_log.direction' => $direction]),
                definition: [
                    'label' => Yii::t('ActivitypubModule.base', 'Direction'),
                    'sortOrder' => 200,
                ],
            ),
            new EnumFilter(
                'status',
                values: ActivityLogEntry::getStatusLabels(),
                apply: static fn(QueryListBuilder $list, string $status) => $list->query()->andWhere(['activitypub_activity_log.status' => $status]),
                definition: [
                    'label' => Yii::t('ActivitypubModule.base', 'Status'),
                    'sortOrder' => 300,
                ],
            ),
            new DateRangeFilter(
                'period',
                column: 'activitypub_activity_log.created_at',
                definition: [
                    'label' => Yii::t('ActivitypubModule.base', 'Period'),
                    'sortOrder' => 400,
                ],
            ),
        ];
    }

    /**
     * @inheritdoc
     */
    protected function sorts(): array
    {
        // Accepted, not offered in a sort select: the table's column headers sort.
        $sorts = [];
        foreach (array_keys(self::SORT_COLUMNS) as $key) {
            $sorts[$key] = null;
            $sorts['-' . $key] = null;
        }

        return $sorts;
    }

    /**
     * @inheritdoc
     */
    protected function createBuilder(ListContext $context): ListBuilder
    {
        // Without the bodies: the table only shows the header fields, the body is in the entry's dialog
        return new QueryListBuilder(ActivityLogEntry::find()->select([
            'activitypub_activity_log.id',
            'activitypub_activity_log.direction',
            'activitypub_activity_log.activity_type',
            'activitypub_activity_log.actor_uri',
            'activitypub_activity_log.status',
            'activitypub_activity_log.note',
            'activitypub_activity_log.created_at',
        ]));
    }

    /**
     * @inheritdoc
     */
    protected function finalize(ListBuilder $builder, array $values, ListContext $context): void
    {
        /** @var QueryListBuilder $builder */
        $sort = $this->value($values, self::SORT_PARAM);
        if ($sort !== null && $this->applySortCallback($builder, $sort, $context)) {
            return;
        }

        $columns = self::SORT_COLUMNS[ltrim((string) $sort, '-')] ?? null;
        if ($columns === null) {
            $builder->query()->orderBy(['activitypub_activity_log.id' => SORT_DESC]);
            return;
        }

        $builder->sortBy($columns, str_starts_with((string) $sort, '-'), 'activitypub_activity_log.id');
    }
}
