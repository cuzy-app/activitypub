<?php

namespace tests\codeception\unit\modules\activitypub;

use humhub\modules\activitypub\components\table\ActivityLogTable;
use humhub\modules\activitypub\controllers\api\ActivityLogController;
use humhub\modules\activitypub\models\ActivityLogEntry;
use humhub\modules\activitypub\widgets\ActivityLogTable as ActivityLogTableWidget;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * The federation activity log table (`GET api/v2/activitypub/activity-log`): search, filters, rows, access
 */
class ActivityLogTableTest extends HumHubDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ActivityLogEntry::deleteAll();
        Yii::$app->db->createCommand()->batchInsert(
            'activitypub_activity_log',
            ['direction', 'activity_type', 'actor_uri', 'status', 'note', 'body', 'created_at'],
            [
                ['in', 'Follow', 'https://mastodon.example/users/anna', 'processed', null, '{"type":"Follow"}', date('Y-m-d H:i:s')],
                ['in', 'Create', 'https://spam.example/users/bot', 'rejected', 'blocked domain', '{}', date('Y-m-d H:i:s')],
                ['out', 'Create', 'https://mastodon.example/inbox', 'failed_transient', '503', '{}', date('Y-m-d H:i:s')],
            ],
        )->execute();
    }

    protected function tearDown(): void
    {
        ActivityLogEntry::deleteAll();
        Yii::$app->request->setQueryParams([]);
        parent::tearDown();
    }

    private function index(array $params): array
    {
        Yii::$app->request->setQueryParams($params);

        return (new ActivityLogController('activity-log', Yii::$app->getModule('activitypub')))->actionIndex();
    }

    public function testFiltersAndRows(): void
    {
        $this->becomeUser('Admin');

        $this->assertSame(3, $this->index([])['total']);
        $this->assertSame(2, $this->index(['q' => 'mastodon.example'])['total']);
        $this->assertSame(1, $this->index(['direction' => ActivityLogEntry::DIRECTION_OUT])['total']);

        $response = $this->index(['status' => ActivityLogEntry::STATUS_REJECTED]);
        $this->assertSame(1, $response['total']);
        $row = $response['results'][0];
        $this->assertSame('Create', $row['cells']->type['text']);
        $this->assertSame('https://spam.example/users/bot', $row['cells']->type['subtitle']);
        $this->assertSame('danger', $row['cells']->status[0]['tone']);
        $this->assertSame('blocked domain', $row['cells']->note['text']);
        $this->assertSame(['view'], array_column($row['actions'], 'id'));
    }

    public function testOnlyForSystemAdministrators(): void
    {
        $this->becomeUser('User1');
        $this->assertFalse((new ActivityLogTable())->canAccess());
    }

    public function testThePageIsADataTableIsland(): void
    {
        $this->becomeUser('Admin');

        $html = ActivityLogTableWidget::widget(['title' => 'Federation activity log']);

        $this->assertStringContainsString('data-table', $html);
        $this->assertStringContainsString('clear-activity-log', $html);
    }
}
