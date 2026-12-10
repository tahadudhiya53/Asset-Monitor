<?php

namespace Tahadudhiya\AssetMonitor\Tests\integration;

use Craft;
use craft\db\Query;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use Tahadudhiya\AssetMonitor\enums\ScanStatus;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\records\UsageRecord;
use Tahadudhiya\AssetMonitor\Tests\_support\AssetMonitorFixture;

/**
 * The website crawl, exports, the console commands, email reports and storage analytics.
 */
class FeaturesTest extends TestCase
{
    use AssetMonitorFixture;

    public function testTheWebsiteCrawlFindsAssetsInPagesAndStylesheets(): void
    {
        $inPage = self::savedAsset('page-image.txt');
        $inCss = self::savedAsset('bg.txt', null, self::$volumeB);
        $notLinked = self::savedAsset('orphan.txt');
        $settings = AssetMonitor::getInstance()->getSettings();
        $settings->frontendScanEnabled = true;
        $settings->frontendDomains = ['www.example.com'];
        $settings->frontendStartUrls = ['https://www.example.com/'];
        $settings->crawlDelay = 0;
        $requests = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/html'], '<html><head><link rel="stylesheet" href="/site.css"></head><body><img src="https://www.example.com/am-test-a/page-image.txt"><a href="/about">About</a><a href="https://evil.example.net/x">Out</a></body></html>'),
            new Response(200, ['Content-Type' => 'text/css'], '.hero{background:url(/am-test-b/bg.txt)}'),
            new Response(301, ['Location' => 'https://www.example.com/about/']),
            new Response(200, ['Content-Type' => 'text/html'], '<p>About</p>'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(static function(callable $handler) use (&$requests) {
            return static function($request, $options) use ($handler, &$requests) {
                $requests[] = (string)$request->getUri();

                return $handler($request, $options);
            };
        });
        $this->resetServices();
        $crawler = AssetMonitor::getInstance()->getCrawler();
        $crawler->httpHandler = $stack;
        $crawler->resolver = static fn(string $host): array => ['93.184.216.34'];

        $this->scan();
        $scans = AssetMonitor::getInstance()->getScans();
        $crawl = $scans->start(ScanType::FRONTEND);
        AssetMonitor::getInstance()->set('crawler', $crawler);
        $this->runJobs();
        $crawl = $scans->get($crawl->id);

        self::assertSame(ScanStatus::COMPLETED, $crawl->status);
        self::assertSame('used', self::statusOf($inPage));
        self::assertSame('used', self::statusOf($inCss));
        self::assertSame('unused', self::statusOf($notLinked));
        self::assertSame('https://www.example.com/', (new Query())->select(['location'])->from(UsageRecord::TABLE)->where(['assetId' => $inPage->id])->scalar());
        // Never left the approved domain, and followed the redirect only after checking it.
        foreach ($requests as $url) {
            self::assertMatchesRegularExpression('#^https://www\.example\.com(/|$)#', $url);
        }
        self::assertContains('https://www.example.com/about/', $requests);
    }

    public function testTheCrawlIsOffUnlessTurnedOn(): void
    {
        $this->expectException(\yii\base\InvalidArgumentException::class);
        AssetMonitor::getInstance()->getScans()->start(ScanType::FRONTEND);
    }

    public function testCsvExportsAreSafeForSpreadsheets(): void
    {
        $asset = self::savedAsset('report.txt');
        \craft\helpers\Db::update(\craft\db\Table::VOLUMES, ['name' => '=HYPERLINK("http://evil")'], ['id' => self::$volumeA->id], [], false);
        Craft::$app->set('volumes', Craft::$app->getComponents()['volumes']);
        $this->scan();

        $handle = fopen('php://memory', 'w+');
        $rows = AssetMonitor::getInstance()->getExports()->writeCsv(ExportType::INVENTORY, ['volumeId' => (int)self::$volumeA->id], null, $handle);
        rewind($handle);
        $csv = (string)stream_get_contents($handle);

        self::assertSame(1, $rows);
        self::assertStringStartsWith("\u{FEFF}\"Asset ID\",Filename", $csv);
        self::assertStringContainsString('report.txt', $csv);
        self::assertStringContainsString("'=HYPERLINK", $csv);
        self::assertStringNotContainsString(',=HYPERLINK', $csv);
        unset($asset);
    }

    public function testEveryCsvReportCanBeWritten(): void
    {
        self::savedAsset('any.txt');
        $this->scan();

        foreach (ExportType::csvTypes() as $type) {
            $handle = fopen('php://memory', 'w+');
            AssetMonitor::getInstance()->getExports()->writeCsv($type, [], null, $handle);
            rewind($handle);
            self::assertNotSame('', trim((string)stream_get_contents($handle), "\u{FEFF}"), $type->value);
        }
    }

    public function testZipExportsKeepLimitsAndNames(): void
    {
        $one = self::savedAsset('same.txt', 'one');
        $two = self::savedAsset('same.txt', 'two', self::$volumeB);
        $user = $this->signIn(true);
        $path = sys_get_temp_dir() . '/am-' . bin2hex(random_bytes(4)) . '.zip';

        try {
            $added = AssetMonitor::getInstance()->getExports()->writeZip([(int)$one->id, (int)$two->id], $user, $path);
            self::assertSame(2, $added);
            $zip = new \ZipArchive();
            $zip->open($path);
            $names = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = $zip->getNameIndex($i);
            }

            $zip->close();
            sort($names);
            self::assertSame([self::$volumeA->handle . '/same.txt', self::$volumeB->handle . '/same.txt'], $names);

            AssetMonitor::getInstance()->getSettings()->maxZipFiles = 1;
            $this->expectException(\Tahadudhiya\AssetMonitor\errors\CleanupException::class);
            AssetMonitor::getInstance()->getExports()->writeZip([(int)$one->id, (int)$two->id], $user, $path . '2');
        } finally {
            @unlink($path);
            @unlink($path . '2');
        }
    }

    public function testConsoleDryRunNeverChangesAnything(): void
    {
        $asset = self::savedAsset('console.txt');
        self::ageAsset($asset);
        $this->scan();
        $controller = new \Tahadudhiya\AssetMonitor\console\controllers\CleanupController('cleanup', AssetMonitor::getInstance());
        $controller->ids = (string)$asset->id;
        $controller->interactive = false;

        ob_start();

        try {
            self::assertSame(0, $controller->actionDryRun());
            // `run` without --confirm, not interactive: refuses.
            self::assertSame(0, $controller->actionRun());
        } finally {
            ob_end_clean();
        }

        self::assertFileExists(self::$root . '/amTestA/console.txt', 'Without a terminal and without --confirm, nothing moves.');
        self::assertNotNull(\craft\elements\Asset::find()->id($asset->id)->one());

        // With --confirm it does, after the same checks.
        $controller->confirm = true;
        ob_start();

        try {
            self::assertSame(0, $controller->actionRun());
        } finally {
            ob_end_clean();
        }

        self::assertFileDoesNotExist(self::$root . '/amTestA/console.txt');
    }

    public function testStorageTotalsDontDoubleCount(): void
    {
        self::savedAsset('a.txt', 'same');
        self::savedAsset('b.txt', 'same', self::$volumeB);
        $used = self::savedAsset('c.txt', 'other bytes');
        self::savedEntry('Uses c', [self::ASSETS => [$used->id]]);
        $this->scan();

        $totals = AssetMonitor::getInstance()->getStorage()->totals(null);
        $byStatus = array_sum($totals['statusBytes']);

        self::assertSame($totals['bytes'], $byStatus, 'Statuses partition the library.');
        self::assertSame(4, $totals['duplicates']['savings'], 'One copy of "same" is kept.');
        self::assertSame(8, $totals['potentialSavings'], 'Both unused copies; duplicates are a separate view.');
    }

    public function testTheAssetsIndexShowsHowOftenEachAssetIsUsed(): void
    {
        $used = self::savedAsset('used-twice.txt');
        $unused = self::savedAsset('lonely.txt');
        self::savedEntry('One', [self::ASSETS => [$used->id]]);
        self::savedEntry('Two', [self::ASSETS => [$used->id]]);
        $this->scan();
        $new = self::savedAsset('after-scan.txt');
        $this->signIn(true);
        AssetMonitor::getInstance()->getAssetsUi()->reset();

        // Through Craft's own column rendering, as the Assets index does.
        $assets = \craft\elements\Asset::find()->id([$used->id, $unused->id, $new->id])->fixedOrder()->all();
        $html = array_map(static fn(\craft\elements\Asset $asset): string => strip_tags((string)$asset->getAttributeHtml(\Tahadudhiya\AssetMonitor\services\AssetsUi::TABLE_ATTRIBUTE)), $assets);

        self::assertSame('Used 2 times', trim($html[0]));
        self::assertSame('Potentially unused', trim($html[1]));
        self::assertSame('Not scanned', trim($html[2]));
        self::assertArrayHasKey(\Tahadudhiya\AssetMonitor\services\AssetsUi::TABLE_ATTRIBUTE, \craft\elements\Asset::tableAttributes());

        // People without Asset Monitor's permission don't get the column.
        $this->signIn(false, ['accessCp', 'viewAssets:' . self::$volumeA->uid]);
        self::assertArrayNotHasKey(\Tahadudhiya\AssetMonitor\services\AssetsUi::TABLE_ATTRIBUTE, \craft\elements\Asset::tableAttributes());

        // And the editor's sidebar box.
        $this->signIn(true);
        self::assertStringContainsString('Used 2 times', AssetMonitor::getInstance()->getAssetsUi()->sidebarHtml($used));
    }

    public function testEmailReportsUseCraftsMailer(): void
    {
        self::savedAsset('mail.txt');
        $this->scan();
        $reports = AssetMonitor::getInstance()->getReports();

        self::assertFalse($reports->send('Subject', 'Body'), 'No recipients: nothing is sent.');

        AssetMonitor::getInstance()->getSettings()->reportRecipients = ['admin@example.com'];
        $sent = [];
        $handler = static function(\yii\mail\MailEvent $event) use (&$sent): void {
            $sent[] = $event->message;
            $event->isValid = false;
        };
        Craft::$app->getMailer()->on(\yii\mail\BaseMailer::EVENT_BEFORE_SEND, $handler);

        try {
            $reports->sendScheduledReport(true);
        } finally {
            Craft::$app->getMailer()->off(\yii\mail\BaseMailer::EVENT_BEFORE_SEND, $handler);
        }

        self::assertCount(1, $sent);
        self::assertSame(['admin@example.com'], array_keys($sent[0]->getTo()));
        self::assertStringContainsString('Potentially unused', $reports->summaryText());
    }
}
