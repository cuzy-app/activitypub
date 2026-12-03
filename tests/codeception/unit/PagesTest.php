<?php

namespace tests\codeception\unit\modules\activitypub;

use humhub\modules\activitypub\controllers\AdminController;
use humhub\modules\activitypub\controllers\SettingsController;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;
use yii\web\Controller;

/**
 * The module's pages render in the HumHub 1.20 layouts: page header, content cards, no legacy panels.
 */
class PagesTest extends HumHubDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Rendering a view needs a current controller and URL
        Yii::$app->controller = new Controller('test', Yii::$app);
        Yii::$app->request->setUrl('/index-test.php?r=test');
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_METHOD']);

        parent::tearDown();
    }

    private function runAction(Controller $controller, string $actionId): string
    {
        $controller->action = $controller->createAction($actionId);
        Yii::$app->controller = $controller;

        return (string) $controller->runAction($actionId);
    }

    public function testAdminSettingsPage(): void
    {
        $this->becomeUser('Admin');

        $html = $this->runAction(new AdminController('admin', Yii::$app->getModule('activitypub')), 'index');

        $this->assertMatchesRegularExpression('#<h1[^>]*>ActivityPub</h1>#', $html);
        $this->assertStringContainsString('r=activitypub%2Fadmin%2Factivity-log', $html, 'tab to the activity log');
        $this->assertStringContainsString('content-card', $html);
        $this->assertStringContainsString('name="ConfigureForm[enabled]"', $html);
        $this->assertStringNotContainsString('panel-heading', $html);
    }

    public function testAdminActivityLogPage(): void
    {
        $this->becomeUser('Admin');

        $html = $this->runAction(new AdminController('admin', Yii::$app->getModule('activitypub')), 'activity-log');

        $this->assertMatchesRegularExpression('#<h1[^>]*>ActivityPub</h1>#', $html);
        $this->assertStringContainsString('Federation activity log', $html);
        $this->assertStringContainsString('data-table', $html);
        $this->assertStringNotContainsString('panel-heading', $html);
    }

    public function testAccountSettingsPage(): void
    {
        $this->becomeUser('User1');

        $html = $this->runAction(new SettingsController('settings', Yii::$app->getModule('activitypub')), 'index');

        $this->assertMatchesRegularExpression('#<h1[^>]*>Fediverse</h1>#', $html);
        $this->assertStringContainsString('Your Fediverse handle', $html);
        $this->assertStringContainsString('id="activitypub-federation-enabled"', $html);
        $this->assertStringNotContainsString('panel-heading', $html);
    }
}
