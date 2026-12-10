<?php

namespace Tahadudhiya\AssetMonitor\Tests\security;

use craft\db\Query;
use craft\elements\Asset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\controllers\AssetsController;
use Tahadudhiya\AssetMonitor\controllers\CleanupController;
use Tahadudhiya\AssetMonitor\controllers\DashboardController;
use Tahadudhiya\AssetMonitor\controllers\DuplicatesController;
use Tahadudhiya\AssetMonitor\controllers\HistoryController;
use Tahadudhiya\AssetMonitor\controllers\IssuesController;
use Tahadudhiya\AssetMonitor\controllers\ProtectionController;
use Tahadudhiya\AssetMonitor\controllers\RecycleBinController;
use Tahadudhiya\AssetMonitor\controllers\ReportsController;
use Tahadudhiya\AssetMonitor\controllers\ScanController;
use Tahadudhiya\AssetMonitor\controllers\SettingsController;
use Tahadudhiya\AssetMonitor\controllers\StorageController;
use Tahadudhiya\AssetMonitor\controllers\UnusedController;
use Tahadudhiya\AssetMonitor\controllers\UsageController;
use Tahadudhiya\AssetMonitor\records\RecycleBinRecord;
use Tahadudhiya\AssetMonitor\Tests\_support\AssetMonitorFixture;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;

/**
 * The controllers as a privileged boundary: each action's permission, CSRF, request methods,
 * malformed input, and that nobody sees assets of volumes they can't view.
 */
class ControllerSecurityTest extends TestCase
{
    use AssetMonitorFixture;

    private const BASE = ['accessCp', 'accessPlugin-asset-monitor'];

    /**
     * Each action and the permissions it needs.
     *
     * @return iterable<string, array{class-string, string, string, list<string>, string}>
     */
    public static function actions(): iterable
    {
        yield 'dashboard' => [DashboardController::class, 'dashboard', 'index', [AssetMonitor::PERMISSION_DASHBOARD], 'GET'];
        yield 'assets' => [AssetsController::class, 'assets', 'index', [AssetMonitor::PERMISSION_ASSETS], 'GET'];
        yield 'asset export' => [AssetsController::class, 'assets', 'export', [AssetMonitor::PERMISSION_ASSETS, AssetMonitor::PERMISSION_EXPORT], 'GET'];
        yield 'bulk' => [AssetsController::class, 'assets', 'bulk', [AssetMonitor::PERMISSION_ASSETS], 'POST'];
        yield 'usage' => [UsageController::class, 'usage', 'index', [AssetMonitor::PERMISSION_USAGE], 'GET'];
        yield 'unused' => [UnusedController::class, 'unused', 'index', [AssetMonitor::PERMISSION_ASSETS], 'GET'];
        yield 'duplicates' => [DuplicatesController::class, 'duplicates', 'index', [AssetMonitor::PERMISSION_DUPLICATES], 'GET'];
        yield 'consolidate' => [DuplicatesController::class, 'duplicates', 'consolidate', [AssetMonitor::PERMISSION_DUPLICATES, AssetMonitor::PERMISSION_CONSOLIDATE], 'POST'];
        yield 'storage' => [StorageController::class, 'storage', 'index', [AssetMonitor::PERMISSION_STORAGE], 'GET'];
        yield 'issues' => [IssuesController::class, 'issues', 'index', [AssetMonitor::PERMISSION_ISSUES], 'GET'];
        yield 'unindexed cleanup' => [IssuesController::class, 'issues', 'unindexed-run', [AssetMonitor::PERMISSION_ISSUES, AssetMonitor::PERMISSION_RECYCLE], 'POST'];
        yield 'protection' => [ProtectionController::class, 'protection', 'save', [AssetMonitor::PERMISSION_PROTECT], 'POST'];
        yield 'cleanup confirm' => [CleanupController::class, 'cleanup', 'confirm', [AssetMonitor::PERMISSION_RECYCLE], 'POST'];
        yield 'restore' => [RecycleBinController::class, 'recycle-bin', 'restore', [AssetMonitor::PERMISSION_RESTORE], 'POST'];
        yield 'purge' => [RecycleBinController::class, 'recycle-bin', 'purge', [AssetMonitor::PERMISSION_PURGE], 'POST'];
        yield 'backup download' => [RecycleBinController::class, 'recycle-bin', 'download', [AssetMonitor::PERMISSION_DOWNLOAD_BACKUPS], 'GET'];
        yield 'history' => [HistoryController::class, 'history', 'index', [AssetMonitor::PERMISSION_LOGS], 'GET'];
        yield 'reports' => [ReportsController::class, 'reports', 'create', [AssetMonitor::PERMISSION_EXPORT], 'POST'];
        yield 'start scan' => [ScanController::class, 'scan', 'start', [AssetMonitor::PERMISSION_RUN_SCANS], 'POST'];
        yield 'cancel scan' => [ScanController::class, 'scan', 'cancel', [AssetMonitor::PERMISSION_CANCEL_SCANS], 'POST'];
        yield 'settings' => [SettingsController::class, 'settings', 'save', [AssetMonitor::PERMISSION_SETTINGS], 'POST'];
    }

    /**
     * @param class-string<\craft\web\Controller> $class
     * @param list<string> $needs
     */
    #[DataProvider('actions')]
    public function testEveryActionRequiresEachOfItsPermissions(string $class, string $id, string $action, array $needs, string $method): void
    {
        foreach ($needs as $missing) {
            $this->signIn(false, [...self::BASE, ...array_diff($needs, [$missing]), ...self::assetPermissions()]);

            try {
                $this->runAction($class, $id, $action, ['type' => 'full', 'ids' => ['1'], 'assetIds' => ['1']], method: $method, json: $method === 'POST');
                self::fail("$id/$action ran without $missing.");
            } catch (ForbiddenHttpException $exception) {
                self::assertSame(403, $exception->statusCode);
            }
        }
    }

    public function testStateChangesNeedPostAndACsrfToken(): void
    {
        $user = $this->signIn(true);

        try {
            $this->runAction(ScanController::class, 'scan', 'start', ['type' => 'full'], $user, withCsrf: false);
            self::fail('Started a scan without a CSRF token.');
        } catch (BadRequestHttpException) {
        }

        try {
            $this->runAction(ScanController::class, 'scan', 'start', ['type' => 'full'], $user, method: 'GET');
            self::fail('Started a scan through GET.');
        } catch (HttpException $exception) {
            self::assertContains($exception->statusCode, [400, 405]);
        }

        self::assertNull(AssetMonitor::getInstance()->getScans()->active());
    }

    /**
     * @return iterable<string, array{class-string, string, string, array<string, mixed>}>
     */
    public static function malformed(): iterable
    {
        yield 'unknown scan type' => [ScanController::class, 'scan', 'start', ['type' => 'everything']];
        yield 'injected asset ID' => [AssetsController::class, 'assets', 'bulk', ['intent' => 'rescan', 'assetIds' => ['1 OR 1=1']]];
        yield 'unknown intent' => [AssetsController::class, 'assets', 'bulk', ['intent' => 'delete', 'assetIds' => ['1']]];
        yield 'too many IDs' => [AssetsController::class, 'assets', 'bulk', ['intent' => 'rescan', 'assetIds' => array_map('strval', range(1, 501))]];
        yield 'array as text' => [ProtectionController::class, 'protection', 'save', ['type' => 'filename', 'category' => 'general', 'pattern' => ['x']]];
        yield 'unknown restore mode' => [RecycleBinController::class, 'recycle-bin', 'restore', ['mode' => 'overwrite', 'ids' => ['1']]];
        yield 'negative operation' => [CleanupController::class, 'cleanup', 'confirm', ['operationId' => '-1', 'token' => 'x']];
        yield 'bad hash' => [DuplicatesController::class, 'duplicates', 'preview', ['hash' => "../../etc", 'primaryId' => '1', 'duplicateIds' => ['2']]];
    }

    /**
     * @param class-string<\craft\web\Controller> $class
     * @param array<string, mixed> $params
     */
    #[DataProvider('malformed')]
    public function testMalformedInputIsRefused(string $class, string $id, string $action, array $params): void
    {
        $this->signIn(true);

        $this->expectException(BadRequestHttpException::class);
        $this->runAction($class, $id, $action, $params);
    }

    public function testMalformedFiltersAreRefused(): void
    {
        $this->signIn(true);

        $this->expectException(BadRequestHttpException::class);
        $this->runAction(AssetsController::class, 'assets', 'index', ['usage' => "unused' OR 1=1"], method: 'GET', json: false);
    }

    public function testRestrictedUsersOnlySeeTheirVolumes(): void
    {
        $visible = self::savedAsset('visible.txt');
        $hidden = self::savedAsset('hidden-secret.txt', null, self::$volumeB);
        self::savedEntry('Secret page', [self::ASSETS => [$hidden->id]]);
        $this->scan();
        $user = $this->signIn(false, [...self::BASE, AssetMonitor::PERMISSION_ASSETS, AssetMonitor::PERMISSION_USAGE, AssetMonitor::PERMISSION_EXPORT, AssetMonitor::PERMISSION_DASHBOARD, 'viewAssets:' . self::$volumeA->uid, 'viewPeerAssets:' . self::$volumeA->uid]);

        $list = self::html($this->runAction(AssetsController::class, 'assets', 'index', [], $user, method: 'GET', json: false));
        self::assertStringContainsString('visible.txt', $list);
        self::assertStringNotContainsString('hidden-secret.txt', $list);

        $usage = self::html($this->runAction(UsageController::class, 'usage', 'index', [], $user, method: 'GET', json: false));
        self::assertStringNotContainsString('hidden-secret.txt', $usage);
        self::assertStringNotContainsString('Secret page', $usage);

        $totals = AssetMonitor::getInstance()->getStorage()->totals($user);
        self::assertSame(1, (int)AssetMonitor::getInstance()->getAssetList()->query([], $user)->andWhere(['assets.volumeId' => [self::$volumeA->id, self::$volumeB->id]])->count('[[assets.id]]'));
        self::assertGreaterThanOrEqual(1, $totals['assets']);

        $csv = $this->runAction(AssetsController::class, 'assets', 'export', ['type' => 'inventory'], $user, method: 'GET', json: false);
        [$handle, $begin, $end] = $csv->stream;
        fseek($handle, $begin);
        $body = (string)stream_get_contents($handle, $end - $begin + 1);
        self::assertStringContainsString('visible.txt', $body);
        self::assertStringNotContainsString('hidden-secret.txt', $body);

        try {
            $this->runAction(AssetsController::class, 'assets', 'view', [], $user, method: 'GET', json: false, routeParams: ['assetId' => $hidden->id]);
            self::fail('Opened an asset of a volume the user can’t view.');
        } catch (ForbiddenHttpException) {
        }

        try {
            $this->runAction(AssetsController::class, 'assets', 'bulk', ['intent' => 'zip', 'assetIds' => [(string)$hidden->id]], $user);
            self::fail('Exported an asset of a volume the user can’t view.');
        } catch (ForbiddenHttpException) {
        }

        unset($visible);
    }

    public function testBackupsDownloadOnlyAsAttachmentsWithPermission(): void
    {
        $asset = self::savedAsset('evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        self::ageAsset($asset);
        $this->scan();
        $preview = AssetMonitor::getInstance()->getCleanup()->preview([(int)$asset->id], null);
        AssetMonitor::getInstance()->getCleanup()->confirm($preview['id'], $preview['token'], null, true);
        $entryId = (int)(new Query())->select(['id'])->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->scalar();

        $user = $this->signIn(false, [...self::BASE, AssetMonitor::PERMISSION_DOWNLOAD_BACKUPS, ...self::assetPermissions()]);
        $response = $this->runAction(RecycleBinController::class, 'recycle-bin', 'download', ['id' => (string)$entryId], $user, method: 'GET', json: false);

        self::assertStringStartsWith('attachment', (string)$response->getHeaders()->get('Content-Disposition'));
        self::assertSame('application/octet-stream', $response->getHeaders()->get('Content-Type'));
        self::assertSame('nosniff', $response->getHeaders()->get('X-Content-Type-Options'));

        // Someone who can't view the volume can't download its backups.
        $other = $this->signIn(false, [...self::BASE, AssetMonitor::PERMISSION_DOWNLOAD_BACKUPS, 'viewAssets:' . self::$volumeB->uid]);
        $this->expectException(ForbiddenHttpException::class);
        $this->runAction(RecycleBinController::class, 'recycle-bin', 'download', ['id' => (string)$entryId], $other, method: 'GET', json: false);
    }

    public function testAnotherPersonsDryRunCantBeReviewedOrConfirmed(): void
    {
        $asset = self::savedAsset('mine.txt');
        self::ageAsset($asset);
        $this->scan();
        $preview = AssetMonitor::getInstance()->getCleanup()->preview([(int)$asset->id], null);
        $stranger = $this->signIn(false, [...self::BASE, AssetMonitor::PERMISSION_RECYCLE, ...self::assetPermissions()]);
        $stranger->id = 999998;

        try {
            $this->runAction(CleanupController::class, 'cleanup', 'confirm', ['operationId' => (string)$preview['id'], 'token' => $preview['token']], $stranger);
            self::fail('Confirmed someone else’s dry run.');
        } catch (ForbiddenHttpException) {
        }

        self::assertNotNull(Asset::find()->id($asset->id)->one());
    }

    public function testSourcePathsOutsideTheProjectAreRefused(): void
    {
        $settings = new \Tahadudhiya\AssetMonitor\models\Settings(['sourcePaths' => ['/etc', '../../..', '@templates']]);
        $settings->validate(['sourcePaths']);

        self::assertNotEmpty($settings->getErrors('sourcePaths'));
        self::assertStringContainsString('/etc', implode(' ', $settings->getErrors('sourcePaths')));
    }

    public function testBackupFilesystemsMustBePrivate(): void
    {
        $settings = new \Tahadudhiya\AssetMonitor\models\Settings(['backupFs' => self::$volumeA->getFsHandle()]);
        $settings->validate(['backupFs']);

        self::assertNotEmpty($settings->getErrors('backupFs'), 'A volume’s public filesystem can’t hold backups.');
    }

    public function testSafetyLimitsCantBeLoosenedBySettings(): void
    {
        $settings = new \Tahadudhiya\AssetMonitor\models\Settings(['minAssetAgeDays' => 0, 'maxScanAgeHours' => 0, 'recycleRetentionDays' => 0, 'maxBulkCleanup' => 10000]);
        $settings->validate(['minAssetAgeDays', 'maxScanAgeHours', 'recycleRetentionDays', 'maxBulkCleanup']);

        foreach (['minAssetAgeDays', 'maxScanAgeHours', 'recycleRetentionDays', 'maxBulkCleanup'] as $attribute) {
            self::assertNotEmpty($settings->getErrors($attribute), $attribute);
        }
    }

    public function testTheCrawlRefusesPrivateAddressesByDefault(): void
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $settings->frontendDomains = ['localhost'];
        $crawler = AssetMonitor::getInstance()->getCrawler();

        $result = $crawler->request('http://localhost/');

        self::assertNotNull($result['error']);
        self::assertStringContainsString('private', $result['error']);
        self::assertNotNull($crawler->request('http://169.254.169.254/latest/meta-data/')['error']);
    }
}
