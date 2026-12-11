<?php

namespace Tahadudhiya\AssetMonitor\Tests\integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\controllers\AssetsController;
use Tahadudhiya\AssetMonitor\controllers\CleanupController;
use Tahadudhiya\AssetMonitor\controllers\DuplicatesController;
use Tahadudhiya\AssetMonitor\controllers\HistoryController;
use Tahadudhiya\AssetMonitor\controllers\OverviewController;
use Tahadudhiya\AssetMonitor\controllers\RecycleBinController;
use Tahadudhiya\AssetMonitor\controllers\SettingsController;
use Tahadudhiya\AssetMonitor\services\Navigation;
use Tahadudhiya\AssetMonitor\Tests\_support\AssetMonitorFixture;

/**
 * Every control panel page renders, with real data after a scan, and shows that data.
 */
class PagesTest extends TestCase
{
    use AssetMonitorFixture;

    /**
     * @return iterable<string, array{class-string, string, string, array<string, mixed>, string}>
     */
    public static function pages(): iterable
    {
        yield 'overview' => [OverviewController::class, 'overview', 'index', [], 'Potentially unused'];
        yield 'overview storage details' => [OverviewController::class, 'overview', 'index', [], 'Storage details'];
        yield 'assets all' => [AssetsController::class, 'assets', 'index', [], 'am-used.txt'];
        yield 'assets all filtered' => [AssetsController::class, 'assets', 'index', ['sort' => 'size', 'dir' => 'desc', 'createdFrom' => '2000-01-01'], 'am-unused.txt'];
        yield 'assets used' => [AssetsController::class, 'assets', 'index', ['view' => 'used'], 'am-used.txt'];
        yield 'assets drafts and revisions' => [AssetsController::class, 'assets', 'index', ['view' => 'review'], 'Assets only drafts'];
        yield 'assets uncertain' => [AssetsController::class, 'assets', 'index', ['view' => 'uncertain'], 'Open one to see why'];
        yield 'assets not scanned' => [AssetsController::class, 'assets', 'index', ['view' => 'not-scanned'], 'Not scanned'];
        yield 'assets duplicates' => [AssetsController::class, 'assets', 'index', ['view' => 'duplicates'], 'copies of'];
        yield 'assets protected' => [AssetsController::class, 'assets', 'index', ['view' => 'protected'], 'Manage the rules in Settings'];
        yield 'assets issues missing' => [AssetsController::class, 'assets', 'index', ['view' => 'issues', 'issue' => 'missing'], 'File missing'];
        yield 'assets issues unindexed' => [AssetsController::class, 'assets', 'index', ['view' => 'issues', 'issue' => 'unindexed'], 'stray.txt'];
        yield 'assets issues oversized' => [AssetsController::class, 'assets', 'index', ['view' => 'issues', 'issue' => 'oversized'], 'Oversized'];
        yield 'assets issues references' => [AssetsController::class, 'assets', 'index', ['view' => 'issues', 'issue' => 'references'], '<td class="am-mono">'];
        yield 'cleanup unused' => [CleanupController::class, 'cleanup', 'index', [], 'am-unused.txt'];
        yield 'cleanup recycle bin' => [CleanupController::class, 'cleanup', 'index', ['tab' => 'bin'], 'recycle bin'];
        yield 'history scans' => [HistoryController::class, 'history', 'index', ['tab' => 'scans'], 'Full scan'];
        yield 'history operations' => [HistoryController::class, 'history', 'index', ['tab' => 'operations'], ''];
        yield 'history log' => [HistoryController::class, 'history', 'index', ['tab' => 'log'], 'scan.completed'];
        yield 'history reports' => [HistoryController::class, 'history', 'index', ['tab' => 'reports'], 'Create a report'];
        yield 'settings scanning' => [SettingsController::class, 'settings', 'index', [], 'Source directories'];
        yield 'settings cleanup' => [SettingsController::class, 'settings', 'index', ['tab' => 'cleanup'], 'Minimum'];
        yield 'settings notifications' => [SettingsController::class, 'settings', 'index', ['tab' => 'notifications'], 'Recipients'];
        yield 'settings protection' => [SettingsController::class, 'settings', 'index', ['tab' => 'protection'], 'Add a rule'];
        yield 'settings advanced' => [SettingsController::class, 'settings', 'index', ['tab' => 'advanced'], 'Batch'];
    }

    /**
     * @param class-string<\craft\web\Controller> $class
     * @param array<string, mixed> $params
     */
    #[DataProvider('pages')]
    public function testEveryPageRendersWithRealData(string $class, string $id, string $action, array $params, string $expect): void
    {
        $this->seed();
        $this->signIn(true);

        $html = self::html($this->runAction($class, $id, $action, $params, method: 'GET', json: false));

        self::assertNotSame('', $html);

        if ($expect !== '') {
            self::assertStringContainsString($expect, $html);
        }
    }

    public function testTheAssetPageShowsWhereItIsUsed(): void
    {
        $asset = $this->seed();
        $this->signIn(true);

        $html = self::html($this->runAction(AssetsController::class, 'assets', 'view', [], method: 'GET', json: false, routeParams: ['assetId' => $asset->id]));

        self::assertStringContainsString('Used page', $html);
        self::assertStringContainsString('AM assets', $html);
    }

    public function testScanAndOperationPagesRender(): void
    {
        $this->seed();
        $this->signIn(true);
        $scan = \Tahadudhiya\AssetMonitor\AssetMonitor::getInstance()->getScans()->latest();

        $html = self::html($this->runAction(HistoryController::class, 'history', 'scan', [], method: 'GET', json: false, routeParams: ['scanId' => $scan->id]));

        self::assertStringContainsString('Relation fields', $html);
    }

    public function testDuplicateCleanupRecycleBinAndOperationPagesRender(): void
    {
        $this->seed();
        $plugin = \Tahadudhiya\AssetMonitor\AssetMonitor::getInstance();
        $user = $this->signIn(true);
        $hash = hash('sha256', 'same bytes');

        $group = self::html($this->runAction(DuplicatesController::class, 'duplicates', 'group', [], $user, method: 'GET', json: false, routeParams: ['hash' => $hash]));
        self::assertStringContainsString('am-copy.txt', $group);

        $old = self::savedAsset('old-page.txt');
        self::ageAsset($old);
        $this->scan();
        $preview = $plugin->getCleanup()->preview([(int)$old->id], $user);
        $review = self::html($this->runAction(\Tahadudhiya\AssetMonitor\controllers\CleanupController::class, 'cleanup', 'review', [], $user, method: 'GET', json: false, routeParams: ['operationId' => $preview['id']]));
        self::assertStringContainsString('dry run', $review);
        self::assertStringContainsString('old-page.txt', $review);

        $plugin->getCleanup()->confirm($preview['id'], $preview['token'], $user, true);
        $operation = self::html($this->runAction(HistoryController::class, 'history', 'operation', [], $user, method: 'GET', json: false, routeParams: ['operationId' => $preview['id']]));
        self::assertStringContainsString('In the recycle bin', $operation);

        $entryId = (int)(new \craft\db\Query())->select(['id'])->from(\Tahadudhiya\AssetMonitor\records\RecycleBinRecord::TABLE)->where(['assetId' => $old->id])->scalar();
        $item = self::html($this->runAction(RecycleBinController::class, 'recycle-bin', 'view', [], $user, method: 'GET', json: false, routeParams: ['id' => $entryId]));
        self::assertStringContainsString('Restore', $item);
        self::assertStringContainsString(hash('sha256', (string)file_get_contents(self::$root . '/backups/' . (new \craft\db\Query())->select(['backupPath'])->from(\Tahadudhiya\AssetMonitor\records\RecycleBinRecord::TABLE)->where(['id' => $entryId])->scalar())), $item);
    }

    /** Content: one used asset, one unused, a duplicate pair, a missing file, an oversized file, a stray file. */
    private function seed(): \craft\elements\Asset
    {
        $used = self::savedAsset('am-used.txt', 'same bytes');
        self::savedAsset('am-copy.txt', 'same bytes', self::$volumeB);
        self::savedAsset('am-unused.txt');
        $missing = self::savedAsset('am-missing.txt');
        @unlink(self::$root . '/amTestA/' . $missing->getFilename());
        file_put_contents(self::$root . '/amTestA/stray.txt', 'no asset');
        self::savedEntry('Used page', [self::ASSETS => [$used->id], self::BODY => '<a href="{asset:999999:url}">gone</a>']);
        \Tahadudhiya\AssetMonitor\AssetMonitor::getInstance()->getSettings()->oversizedThresholds = ['image' => 5, 'document' => 0.000001, 'video' => 100, 'audio' => 25, 'archive' => 100, 'other' => 0.000001];
        $this->scan();

        return $used;
    }

    public function testEarlierAddressesLeadToTheirNewPlace(): void
    {
        $this->signIn(true);

        foreach (Navigation::legacyRedirects() as $from => $to) {
            $response = $this->runAction(OverviewController::class, 'overview', 'legacy', [], method: 'GET', json: false, routeParams: ['from' => $from]);
            self::assertSame(301, $response->getStatusCode(), $from);
            self::assertStringContainsString($to, (string)$response->getHeaders()->get('Location'), $from);
        }
    }

    public function testSectionsAndTabsFollowPermissions(): void
    {
        $navigation = AssetMonitor::getInstance()->getNavigation();
        $admin = $this->signIn(true);
        self::assertSame([Navigation::OVERVIEW, Navigation::ASSETS, Navigation::CLEANUP, Navigation::HISTORY, Navigation::SETTINGS], array_keys($navigation->subnav($admin)));

        $viewer = $this->signIn(false, ['accessCp', AssetMonitor::PERMISSION_ASSETS]);
        self::assertSame([Navigation::ASSETS, Navigation::CLEANUP], array_keys($navigation->subnav($viewer)));
        self::assertArrayNotHasKey('duplicates', $navigation->tabs(Navigation::ASSETS, $viewer));
        self::assertArrayNotHasKey('issues', $navigation->tabs(Navigation::ASSETS, $viewer));
        // A tab the person may not open falls back to the first they may.
        self::assertSame('all', $navigation->currentTab(Navigation::ASSETS, 'duplicates', $viewer));
        self::assertNull($navigation->currentTab(Navigation::SETTINGS, 'protection', $viewer));
    }
}
