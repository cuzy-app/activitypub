<?php

namespace humhub\modules\activitypub\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * One recorded federation activity (debug log).
 *
 * @property int $id
 * @property string $direction
 * @property string|null $activity_type
 * @property string|null $actor_uri
 * @property string $status
 * @property string|null $note
 * @property string|null $body
 * @property string $created_at
 */
class ActivityLogEntry extends ActiveRecord
{
    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const STATUS_PROCESSED = 'processed';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED_TRANSIENT = 'failed_transient';
    public const STATUS_FAILED_PERMANENT = 'failed_permanent';

    public static function tableName()
    {
        return 'activitypub_activity_log';
    }

    /** @return array<string, string> direction => label */
    public static function getDirectionLabels(): array
    {
        return [
            self::DIRECTION_IN => Yii::t('ActivitypubModule.base', 'Inbound'),
            self::DIRECTION_OUT => Yii::t('ActivitypubModule.base', 'Outbound'),
        ];
    }

    /** @return array<string, string> status => label */
    public static function getStatusLabels(): array
    {
        return [
            self::STATUS_PROCESSED => Yii::t('ActivitypubModule.base', 'Processed'),
            self::STATUS_REJECTED => Yii::t('ActivitypubModule.base', 'Rejected'),
            self::STATUS_DELIVERED => Yii::t('ActivitypubModule.base', 'Delivered'),
            self::STATUS_FAILED_TRANSIENT => Yii::t('ActivitypubModule.base', 'Failed (will retry)'),
            self::STATUS_FAILED_PERMANENT => Yii::t('ActivitypubModule.base', 'Failed'),
        ];
    }

    /** @return array<string, string> status => tone of its badge */
    public static function getStatusTones(): array
    {
        return [
            self::STATUS_PROCESSED => 'success',
            self::STATUS_REJECTED => 'danger',
            self::STATUS_DELIVERED => 'success',
            self::STATUS_FAILED_TRANSIENT => 'warning',
            self::STATUS_FAILED_PERMANENT => 'danger',
        ];
    }
}
