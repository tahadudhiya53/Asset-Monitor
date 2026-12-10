<?php

namespace Tahadudhiya\AssetMonitor\Tests\integration;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use craft\elements\User;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\detectors\BaseDetector;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\enums\ScanStatus;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\events\RegisterDetectorsEvent;
use Tahadudhiya\AssetMonitor\models\DetectorBatch;
use Tahadudhiya\AssetMonitor\models\ScanContext;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\IssueRecord;
use Tahadudhiya\AssetMonitor\records\UsageRecord;
use Tahadudhiya\AssetMonitor\services\Detection;
use Tahadudhiya\AssetMonitor\Tests\_support\AssetMonitorFixture;
use yii\base\Event;

/**
 * Scanning real Craft content: every way an asset can be referenced, how each is classified, and
 * what happens when a check can't complete.
 */
class ScanTest extends TestCase
{
    use AssetMonitorFixture;

    public function testAFullScanReadsEveryAssetAndCompletesEveryCheck(): void
    {
        $assets = [self::savedAsset('a.txt'), self::savedAsset('b.txt', null, self::$volumeB)];

        $scan = $this->scan();

        self::assertSame(ScanStatus::COMPLETED, $scan->status);
        self::assertSame(2, $scan->processedItems);
        self::assertTrue($scan->detectorsComplete());
        self::assertSame(['relations', 'content', 'user-photos', 'templates'], array_keys($scan->detectors));

        foreach ($assets as $asset) {
            self::assertSame('unused', self::statusOf($asset));
        }
    }

    public function testRelationsInEntriesNestedEntriesAndGlobals(): void
    {
        $inEntry = self::savedAsset('entry.txt');
        $inBlock = self::savedAsset('block.txt');
        $inGlobal = self::savedAsset('global.txt');
        $disabled = self::savedAsset('disabled.txt');
        $entry = self::savedEntry('Page', [self::ASSETS => [$inEntry->id]]);
        self::savedBlock($entry, [$inBlock->id]);
        $globals = Craft::$app->getGlobals()->getSetById((int)self::$globals->id, self::$primarySiteId);
        $globals->setFieldValue(self::ASSETS, [$inGlobal->id]);
        self::assertTrue(Craft::$app->getElements()->saveElement($globals));
        self::savedEntry('Off', [self::ASSETS => [$disabled->id]], enabled: false);

        $this->scan();

        foreach ([$inEntry, $inBlock, $inGlobal, $disabled] as $asset) {
            self::assertSame('used', self::statusOf($asset), $asset->filename);
        }

        // The Matrix block's evidence points at the entry that owns it.
        $root = (new Query())->select(['rootElementId'])->from(UsageRecord::TABLE)->where(['assetId' => $inBlock->id, 'sourceState' => 'live'])->scalar();
        self::assertSame((int)$entry->id, (int)$root);
    }

    public function testUserPhotos(): void
    {
        $photo = self::savedAsset('face.txt');
        $userId = (int)(new Query())->select(['id'])->from(\craft\db\Table::USERS)->orderBy(['id' => SORT_ASC])->scalar();
        \craft\helpers\Db::update(\craft\db\Table::USERS, ['photoId' => $photo->id], ['id' => $userId], [], false);

        $this->scan();

        self::assertSame('used', self::statusOf($photo));
    }

    public function testDraftsRevisionsAndTrashKeepAssetsOutOfCleanup(): void
    {
        $inDraft = self::savedAsset('draft.txt');
        $inRevision = self::savedAsset('revision.txt');
        $inTrash = self::savedAsset('trash.txt');

        $entry = self::savedEntry('Drafted');
        $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
        $draft->setFieldValue(self::ASSETS, [$inDraft->id]);
        self::assertTrue(Craft::$app->getElements()->saveElement($draft));

        $revised = self::savedEntry('Revised', [self::ASSETS => [$inRevision->id]]);
        Craft::$app->getRevisions()->createRevision($revised);
        $revised->setFieldValue(self::ASSETS, []);
        self::assertTrue(Craft::$app->getElements()->saveElement($revised));
        Craft::$app->getRevisions()->createRevision($revised);

        $trashed = self::savedEntry('Trashed', [self::ASSETS => [$inTrash->id]]);
        self::assertTrue(Craft::$app->getElements()->deleteElement($trashed));

        $this->scan();

        self::assertSame('draft', self::statusOf($inDraft));
        self::assertSame('revision', self::statusOf($inRevision));
        self::assertSame('uncertain', self::statusOf($inTrash));
    }

    public function testReferencesInFieldContent(): void
    {
        $tagged = self::savedAsset('tagged.txt');
        $linked = self::savedAsset('linked.txt');
        $encoded = self::savedAsset('my-file.txt');
        $transformed = self::savedAsset('photo.txt', null, self::$volumeB);
        self::savedEntry('Rich', [self::BODY => implode("\n", [
            '<p><img src="{asset:' . $tagged->id . ':url}" alt=""></p>',
            '<a href="/am-test-a/linked.txt?v=2#x">Download</a>',
            '<a href="/am-test-a/my%2Dfile.txt">Encoded</a>',
            '<img srcset="/am-test-b/_thumb/photo.webp 400w">',
            '<img src="{asset:99999999:url}">',
            '<img src="/am-test-a/nowhere.txt">',
        ])]);

        $this->scan();

        foreach ([$tagged, $linked, $encoded, $transformed] as $asset) {
            self::assertSame('used', self::statusOf($asset), $asset->filename);
        }

        self::assertSame('reference-tag', (new Query())->select(['method'])->from(UsageRecord::TABLE)->where(['assetId' => $tagged->id])->scalar());
        self::assertSame('AM body', (new Query())->select(['fieldName'])->from(UsageRecord::TABLE)->where(['assetId' => $linked->id])->scalar());

        // References to assets that don't exist are reported, not ignored.
        $unresolved = (new Query())->select(['path'])->from(IssueRecord::TABLE)->where(['type' => IssueType::UNRESOLVED_REFERENCE->value])->column();
        self::assertContains('{asset:99999999}', $unresolved);
        self::assertTrue((bool)array_filter($unresolved, static fn(string $path): bool => str_contains($path, 'nowhere.txt')));
    }

    public function testUrlEncodedReferenceTagsCountAsUse(): void
    {
        $asset = self::savedAsset('encoded.txt');
        self::ageAsset($asset);
        self::savedEntry('Encoded', [self::BODY => '<img src="%7Basset%3A' . $asset->id . '%3Aurl%7D" alt="">']);

        $this->scan();

        self::assertSame('used', self::statusOf($asset));
        // And the live check before cleanup sees it too.
        self::assertArrayHasKey(\Tahadudhiya\AssetMonitor\helpers\Eligibility::USED_NOW, AssetMonitor::getInstance()->getCleanup()->check((int)$asset->id, null)['blockers']);
    }

    public function testReferencesInTemplatesAndSourceFiles(): void
    {
        $queried = self::savedAsset('company-logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $inHtml = self::savedAsset('hero.txt');
        $inCss = self::savedAsset('banner.txt', null, self::$volumeB);
        $byId = self::savedAsset('by-id.txt');
        $nameOnly = self::savedAsset('mentioned.txt');
        self::writeTemplate('header.twig', "{% set logo = craft.assets()\n    .filename('company-logo.svg')\n    .one() %}\n<img src=\"/am-test-a/hero.txt\">\n{% set x = craft.assets().id({$byId->id}).one() %}");
        self::writeTemplate('site.css', ".hero { background-image: url('/am-test-b/banner.txt'); }");
        self::writeTemplate('notes.js', "const label = 'see mentioned.txt for details';");
        self::writeTemplate('.env', 'SECRET=/am-test-a/mentioned.txt');

        $scan = $this->scan();

        self::assertSame('used', self::statusOf($queried));
        self::assertSame('used', self::statusOf($inHtml));
        self::assertSame('used', self::statusOf($inCss));
        self::assertSame('used', self::statusOf($byId));
        // A bare file name is only a possible reference: the asset is uncertain, never used or unused.
        self::assertSame('uncertain', self::statusOf($nameOnly));
        // Evidence names the file and line, never an absolute server path.
        $location = (string)(new Query())->select(['location'])->from(UsageRecord::TABLE)->where(['assetId' => $queried->id])->scalar();
        self::assertMatchesRegularExpression('/header\.twig:1$/', $location);
        self::assertStringNotContainsString('/var/www', $location);
        self::assertNotNull($scan->sourceFingerprint);
    }

    public function testDynamicTemplateQueriesMakeTheirVolumeUncertain(): void
    {
        $inA = self::savedAsset('dyn-a.txt');
        $inB = self::savedAsset('dyn-b.txt', null, self::$volumeB);
        self::writeTemplate('gallery.twig', "{% for img in craft.assets().volume('" . self::$volumeA->handle . "').all() %}{{ img.url }}{% endfor %}");

        $this->scan();

        self::assertSame('uncertain', self::statusOf($inA));
        self::assertSame('unused', self::statusOf($inB));

        AssetMonitor::getInstance()->getSettings()->dynamicReferencesUncertain = false;
        $this->scan();
        self::assertSame('unused', self::statusOf($inA), 'Only when the setting says so.');
    }

    public function testAFailedDetectorMakesEveryAssetUncertainNeverUnused(): void
    {
        $asset = self::savedAsset('lonely.txt');
        $handler = static function(RegisterDetectorsEvent $event): void {
            $event->detectors[] = new class() extends BaseDetector {
                public static function handle(): string
                {
                    return 'always-fails';
                }

                public static function displayName(): string
                {
                    return 'Always fails';
                }

                public function count(ScanContext $context): int
                {
                    return 1;
                }

                public function detect(ScanContext $context, mixed $cursor, int $limit): DetectorBatch
                {
                    throw new \RuntimeException('Remote API down');
                }

                public function currentUses(Asset $asset): array
                {
                    return [];
                }
            };
        };
        Event::on(Detection::class, Detection::EVENT_REGISTER_DETECTORS, $handler);

        try {
            $scan = $this->scan();
        } finally {
            Event::off(Detection::class, Detection::EVENT_REGISTER_DETECTORS, $handler);
        }

        self::assertSame(ScanStatus::COMPLETED, $scan->status);
        self::assertSame('failed', $scan->detectors['always-fails']);
        self::assertSame('uncertain', self::statusOf($asset));
        self::assertSame('detector-incomplete', (new Query())->select(['reasonCode'])->from(AssetRecord::TABLE)->where(['assetId' => $asset->id])->scalar());
        self::assertSame(0, (int)(new Query())->select(['detectorsComplete'])->from(AssetRecord::TABLE)->where(['assetId' => $asset->id])->scalar());
    }

    public function testTurningContentScanningOffMakesAssetsUncertain(): void
    {
        $asset = self::savedAsset('quiet.txt');
        AssetMonitor::getInstance()->getSettings()->scanContent = false;

        $this->scan();

        self::assertSame('uncertain', self::statusOf($asset));
        self::assertSame('detector-disabled', (new Query())->select(['reasonCode'])->from(AssetRecord::TABLE)->where(['assetId' => $asset->id])->scalar());
    }

    public function testMissingAndUnreadableFiles(): void
    {
        $missing = self::savedAsset('missing.txt');
        $locked = self::savedAsset('locked.txt');
        unlink(self::$root . '/amTestA/missing.txt');
        chmod(self::$root . '/amTestA/locked.txt', 0000);

        try {
            $this->scan();
        } finally {
            chmod(self::$root . '/amTestA/locked.txt', 0644);
        }

        $status = static fn(Asset $a): string => (string)(new Query())->select(['fileStatus'])->from(AssetRecord::TABLE)->where(['assetId' => $a->id])->scalar();
        self::assertSame('missing', $status($missing));

        // Only meaningful where the test doesn't run as root (root reads anything).
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            self::assertSame('permission', $status($locked));
            self::assertSame('uncertain', self::statusOf($locked), 'An unreadable file is never called unused.');
        }
    }

    public function testDuplicatesAcrossVolumesNamesAndFolders(): void
    {
        $one = self::savedAsset('one.txt', 'identical content');
        $two = self::savedAsset('two.txt', 'identical content', self::$volumeB, 'deep/er');
        $sameSizeOther = self::savedAsset('three.txt', 'different content');
        $unique = self::savedAsset('four.txt', 'a much longer body that nothing else shares');

        $this->scan();

        $row = static fn(Asset $a): array => (new Query())->from(AssetRecord::TABLE)->where(['assetId' => $a->id])->one();
        self::assertSame(hash('sha256', 'identical content'), $row($one)['contentHash']);
        self::assertSame($row($one)['contentHash'], $row($two)['contentHash']);
        self::assertSame(1, (int)$row($one)['isDuplicate']);
        self::assertSame(1, (int)$row($two)['isDuplicate']);
        self::assertSame(0, (int)$row($sameSizeOther)['isDuplicate']);
        self::assertNull($row($unique)['contentHash'], 'A file of a unique size is never read.');

        $group = AssetMonitor::getInstance()->getHashes()->group($row($one)['contentHash'], null);
        self::assertCount(2, $group['members']);
        self::assertSame(strlen('identical content'), $group['savings']);
    }

    public function testUnindexedFilesAreFoundAndTransformsLeftOut(): void
    {
        self::savedAsset('indexed.txt');
        file_put_contents(self::$root . '/amTestA/stray.txt', 'no asset');
        mkdir(self::$root . '/amTestA/_thumb', 0777, true);
        file_put_contents(self::$root . '/amTestA/_thumb/indexed.txt', 'a transform');
        file_put_contents(self::$root . '/amTestA/.DS_Store', 'x');

        $scan = $this->scan();
        $paths = (new Query())->select(['path'])->from(IssueRecord::TABLE)->where(['type' => IssueType::UNINDEXED->value, 'volumeId' => self::$volumeA->id])->column();

        self::assertSame(['stray.txt'], $paths);
        self::assertSame(strlen('a transform'), $scan->summary['transformBytes']);
    }

    public function testContentChangesAreReadAgainInTheBackground(): void
    {
        $asset = self::savedAsset('later.txt');
        $this->scan();
        self::assertSame('unused', self::statusOf($asset));

        // Someone relates it after the scan: Craft's events record the change.
        self::savedEntry('Later', [self::ASSETS => [$asset->id]]);
        AssetMonitor::getInstance()->flushChanges();
        self::assertGreaterThan(0, AssetMonitor::getInstance()->getDetection()->pendingChanges());

        AssetMonitor::getInstance()->getDetection()->processChanges(500);

        self::assertSame('used', self::statusOf($asset));
    }

    public function testRemovingAReferenceMarksTheAssetStaleUntilReadAgain(): void
    {
        $asset = self::savedAsset('was-used.txt');
        $entry = self::savedEntry('Uses it', [self::ASSETS => [$asset->id]]);
        $this->scan();
        self::assertSame('used', self::statusOf($asset));

        $entry->setFieldValue(self::ASSETS, []);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry));
        AssetMonitor::getInstance()->flushChanges();

        self::assertSame(1, (int)(new Query())->select(['stale'])->from(AssetRecord::TABLE)->where(['assetId' => $asset->id])->scalar());
        AssetMonitor::getInstance()->getDetection()->processChanges(500);
        // Its own revision still holds it.
        self::assertSame('revision', self::statusOf($asset));
    }

    public function testIncrementalVolumeAndAssetScans(): void
    {
        $a = self::savedAsset('inc-a.txt');
        // Saved well before the scan (the comparison is inclusive to the second, so nothing is missed).
        $hourAgo = \craft\helpers\Db::prepareDateForDb(new \DateTime('-1 hour'));
        \craft\helpers\Db::update(\craft\db\Table::ELEMENTS, ['dateUpdated' => $hourAgo], ['id' => $a->id], [], false);
        \craft\helpers\Db::update(\craft\db\Table::ASSETS, ['dateModified' => $hourAgo], ['id' => $a->id], [], false);
        \craft\helpers\Db::update(\Tahadudhiya\AssetMonitor\records\ScanRecord::TABLE, ['startedAt' => $hourAgo], ['status' => 'completed'], [], false);
        $this->scan();
        \craft\helpers\Db::update(\Tahadudhiya\AssetMonitor\records\ScanRecord::TABLE, ['startedAt' => \craft\helpers\Db::prepareDateForDb(new \DateTime('-30 minutes'))], ['status' => 'completed'], [], false);
        $b = self::savedAsset('inc-b.txt', null, self::$volumeB);

        $incremental = $this->scan(ScanType::INCREMENTAL);
        self::assertSame(ScanType::INCREMENTAL, $incremental->type);
        self::assertContains((int)$b->id, $incremental->scope['assetIds']);
        self::assertNotContains((int)$a->id, $incremental->scope['assetIds']);
        self::assertSame('unused', self::statusOf($b));

        $volume = $this->scan(ScanType::VOLUME, ['volumeIds' => [(int)self::$volumeB->id]]);
        self::assertSame(1, $volume->processedItems);

        $single = $this->scan(ScanType::ASSETS, ['assetIds' => [(int)$a->id]]);
        self::assertSame(1, $single->processedItems);
        self::assertSame((int)$single->id, (int)(new Query())->select(['scanId'])->from(AssetRecord::TABLE)->where(['assetId' => $a->id])->scalar());
    }

    public function testOnlyOneScanRunsAtATimeAndCancellingStopsIt(): void
    {
        self::savedAsset('x.txt');
        $scans = AssetMonitor::getInstance()->getScans();
        $first = $scans->start(ScanType::FULL);

        try {
            $scans->start(ScanType::FULL);
            self::fail('A second scan started.');
        } catch (\Tahadudhiya\AssetMonitor\errors\ScanInProgressException) {
        }

        self::assertTrue($scans->cancel($first->id, null));
        $this->runJobs();
        self::assertSame(ScanStatus::CANCELLED, $scans->get($first->id)?->status);
        self::assertNull($scans->active());
    }

    public function testAnAbandonedScanIsStoppedSoItNeverBlocksForever(): void
    {
        $scans = AssetMonitor::getInstance()->getScans();
        $scan = $scans->start(ScanType::FULL);
        $this->pushed = [];
        \craft\helpers\Db::update(\Tahadudhiya\AssetMonitor\records\ScanRecord::TABLE, ['dateUpdated' => \craft\helpers\Db::prepareDateForDb(new \DateTime('-7 hours'))], ['id' => $scan->id], [], false);

        self::assertNull($scans->active());
        self::assertSame(ScanStatus::FAILED, $scans->get($scan->id)?->status);
    }

    public function testInstallingChangedNothingAndScanningWritesNoAsset(): void
    {
        $asset = self::savedAsset('untouched.txt', 'exact bytes');
        $before = (new Query())->from(\craft\db\Table::ASSETS)->where(['id' => $asset->id])->one();
        $beforeElement = (new Query())->select(['dateUpdated'])->from(\craft\db\Table::ELEMENTS)->where(['id' => $asset->id])->scalar();

        $this->scan();

        self::assertSame($before, (new Query())->from(\craft\db\Table::ASSETS)->where(['id' => $asset->id])->one());
        self::assertSame($beforeElement, (new Query())->select(['dateUpdated'])->from(\craft\db\Table::ELEMENTS)->where(['id' => $asset->id])->scalar());
        self::assertSame('exact bytes', file_get_contents(self::$root . '/amTestA/untouched.txt'));
        self::assertInstanceOf(User::class, new User());
    }
}
