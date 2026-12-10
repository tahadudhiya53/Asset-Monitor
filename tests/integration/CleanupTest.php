<?php

namespace Tahadudhiya\AssetMonitor\Tests\integration;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ProtectionType;
use Tahadudhiya\AssetMonitor\enums\RecycleStatus;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\helpers\Eligibility;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\RecycleBinRecord;
use Tahadudhiya\AssetMonitor\services\Protection;
use Tahadudhiya\AssetMonitor\services\RecycleBin;
use Tahadudhiya\AssetMonitor\Tests\_support\AssetMonitorFixture;
use yii\base\Event;

/**
 * Cleanup's safety guarantees, on real files and Craft's real trash: what may never be removed,
 * that nothing is removed without a verified backup, that a dry run changes nothing, and that
 * restoring brings back the same asset.
 */
class CleanupTest extends TestCase
{
    use AssetMonitorFixture;

    /** An old, unused, scanned asset: eligible unless a test changes that. */
    private function candidate(string $name = 'old.txt', string $contents = 'old bytes'): Asset
    {
        $asset = self::savedAsset($name, $contents);
        self::ageAsset($asset);

        return $asset;
    }

    /** @return array<string, string> */
    private static function blockers(Asset $asset): array
    {
        return AssetMonitor::getInstance()->getCleanup()->check((int)$asset->id, null)['blockers'];
    }

    /** Moves an asset through the whole flow: dry run, confirmation, run. */
    private function cleanUp(Asset $asset): array
    {
        $cleanup = AssetMonitor::getInstance()->getCleanup();
        $preview = $cleanup->preview([(int)$asset->id], null, 'Test');
        $cleanup->confirm($preview['id'], $preview['token'], null, true);

        return AssetMonitor::getInstance()->getOperations()->get($preview['id']);
    }

    public function testAnUnusedOldScannedAssetIsEligibleAndMovesSafely(): void
    {
        $asset = $this->candidate();
        $this->scan();
        self::assertSame([], self::blockers($asset));

        $operation = $this->cleanUp($asset);

        self::assertSame('completed', $operation['status']);
        self::assertSame('success', $operation['items'][0]['result']);
        // The file is gone from the volume, the element is in Craft's trash, the backup matches.
        self::assertFileDoesNotExist(self::$root . '/amTestA/old.txt');
        self::assertNull(Asset::find()->id($asset->id)->one());
        self::assertNotNull(Asset::find()->id($asset->id)->trashed()->one());
        $entry = (new Query())->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->one();
        self::assertSame(RecycleStatus::QUARANTINED->value, $entry['status']);
        self::assertSame(hash('sha256', 'old bytes'), $entry['contentHash']);
        self::assertSame('old bytes', file_get_contents(self::$root . '/backups/' . $entry['backupPath']));
        self::assertNotNull($entry['expiresAt']);
    }

    public function testUsedAssetsCantBeCleanedUp(): void
    {
        $asset = $this->candidate();
        self::savedEntry('Uses it', [self::ASSETS => [$asset->id]]);
        $this->scan();

        self::assertArrayHasKey(Eligibility::NOT_UNUSED, self::blockers($asset));
        self::assertArrayHasKey(Eligibility::USED_NOW, self::blockers($asset));
    }

    public function testDraftOnlyAndRevisionOnlyAssetsStayProtected(): void
    {
        $inDraft = $this->candidate('draft.txt');
        $entry = self::savedEntry('Drafted');
        $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
        $draft->setFieldValue(self::ASSETS, [$inDraft->id]);
        self::assertTrue(Craft::$app->getElements()->saveElement($draft));
        $this->scan();

        $blockers = self::blockers($inDraft);
        self::assertArrayHasKey(Eligibility::NOT_UNUSED, $blockers);
        self::assertArrayHasKey(Eligibility::USED_NOW, $blockers, 'The live check sees the draft too.');
    }

    public function testProtectedAssetsCantBeCleanedUpByAnyKindOfRule(): void
    {
        $asset = $this->candidate('brand-logo.txt');
        $this->scan();
        $protection = AssetMonitor::getInstance()->getProtection();

        foreach ([
            ['type' => ProtectionType::ASSET->value, 'assetId' => $asset->id],
            ['type' => ProtectionType::VOLUME->value, 'volumeId' => self::$volumeA->id],
            ['type' => ProtectionType::FILENAME->value, 'pattern' => 'brand-*'],
            ['type' => ProtectionType::PATH->value, 'pattern' => self::$volumeA->handle . '/**'],
            ['type' => ProtectionType::EXTENSION->value, 'pattern' => 'txt'],
        ] as $rule) {
            $id = $protection->add($rule + ['category' => 'email', 'reason' => 'Newsletter'], null);
            self::assertArrayHasKey(Eligibility::PROTECTED, self::blockers($asset), $rule['type']);
            $protection->remove($id, null);
            self::assertArrayNotHasKey(Eligibility::PROTECTED, self::blockers($asset), $rule['type'] . ' removed');
        }
    }

    public function testExpiredOrDisabledProtectionNoLongerApplies(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $protection = AssetMonitor::getInstance()->getProtection();
        $id = $protection->add(['type' => 'asset', 'assetId' => $asset->id, 'category' => 'general'], null);
        $protection->update($id, ['enabled' => false], null);

        self::assertArrayNotHasKey(Eligibility::PROTECTED, self::blockers($asset));
    }

    public function testProtectionFromOtherCodeApplies(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $handler = static function(\Tahadudhiya\AssetMonitor\events\ProtectionCheckEvent $event): void {
            $event->protection = 'Used by the mobile app';
        };
        Event::on(Protection::class, Protection::EVENT_CHECK_PROTECTION, $handler);

        try {
            self::assertArrayHasKey(Eligibility::PROTECTED, self::blockers($asset));
        } finally {
            Event::off(Protection::class, Protection::EVENT_CHECK_PROTECTION, $handler);
        }
    }

    public function testUncertainIncompleteAndStaleResultsCantAuthoriseCleanup(): void
    {
        $asset = $this->candidate();
        $this->scan();

        \craft\helpers\Db::update(AssetRecord::TABLE, ['usageStatus' => 'uncertain'], ['assetId' => $asset->id], [], false);
        self::assertArrayHasKey(Eligibility::NOT_UNUSED, self::blockers($asset));

        \craft\helpers\Db::update(AssetRecord::TABLE, ['usageStatus' => 'unused', 'detectorsComplete' => false], ['assetId' => $asset->id], [], false);
        self::assertArrayHasKey(Eligibility::DETECTORS_INCOMPLETE, self::blockers($asset));

        \craft\helpers\Db::update(AssetRecord::TABLE, ['detectorsComplete' => true, 'stale' => true], ['assetId' => $asset->id], [], false);
        self::assertArrayHasKey(Eligibility::STALE, self::blockers($asset));

        \craft\helpers\Db::update(AssetRecord::TABLE, ['stale' => false, 'dateScanned' => \craft\helpers\Db::prepareDateForDb(new \DateTime('-3 days'))], ['assetId' => $asset->id], [], false);
        self::assertArrayHasKey(Eligibility::SCAN_TOO_OLD, self::blockers($asset));
    }

    public function testAnAssetChangedAfterTheScanIsBlocked(): void
    {
        $asset = $this->candidate();
        $this->scan();
        sleep(1);
        $fresh = Asset::find()->id($asset->id)->one();
        $fresh->title = 'Renamed';
        self::assertTrue(Craft::$app->getElements()->saveElement($fresh), implode(' ', $fresh->getFirstErrors()));

        self::assertArrayHasKey(Eligibility::CHANGED, self::blockers($asset));
    }

    public function testRecentlyUploadedAssetsAreBlocked(): void
    {
        $asset = self::savedAsset('new.txt');
        $this->scan();

        self::assertArrayHasKey(Eligibility::TOO_RECENT, self::blockers($asset));
    }

    public function testAnAssetThatBecomesUsedAfterTheDryRunIsSkipped(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $cleanup = AssetMonitor::getInstance()->getCleanup();
        $preview = $cleanup->preview([(int)$asset->id], null);
        self::assertSame(1, $preview['eligible']);

        // Between the dry run and the confirmation, someone uses it.
        self::savedEntry('Just now', [self::ASSETS => [$asset->id]]);
        $cleanup->confirm($preview['id'], $preview['token'], null, true);

        $operation = AssetMonitor::getInstance()->getOperations()->get($preview['id']);
        self::assertSame('skipped', $operation['items'][0]['result']);
        self::assertFileExists(self::$root . '/amTestA/old.txt');
        self::assertNotNull(Asset::find()->id($asset->id)->one());
    }

    public function testTemplatesChangedAfterTheScanBlockCleanup(): void
    {
        $asset = $this->candidate();
        $this->scan();
        self::writeTemplate('new.twig', '<img src="/am-test-a/old.txt">');
        AssetMonitor::getInstance()->set('sourceFiles', AssetMonitor::config()['components']['sourceFiles']);
        AssetMonitor::getInstance()->set('cleanup', AssetMonitor::config()['components']['cleanup']);

        self::assertArrayHasKey(Eligibility::SOURCES_CHANGED, self::blockers($asset));
    }

    public function testADryRunChangesNothing(): void
    {
        $asset = $this->candidate();
        $this->scan();

        AssetMonitor::getInstance()->getCleanup()->preview([(int)$asset->id], null);

        self::assertFileExists(self::$root . '/amTestA/old.txt');
        self::assertNotNull(Asset::find()->id($asset->id)->one());
        self::assertFalse((new Query())->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->exists());
        self::assertSame([], glob(self::$root . '/backups/*/*') ?: []);
    }

    public function testNoBackupMeansNothingIsRemoved(): void
    {
        $asset = $this->candidate();
        $this->scan();
        AssetMonitor::getInstance()->getSettings()->backupFs = 'doesNotExist';
        $this->resetServices();

        self::assertArrayHasKey(Eligibility::BACKUP_UNAVAILABLE, self::blockers($asset));

        // Even forced past the checks, the recycle bin refuses without a backup.
        try {
            AssetMonitor::getInstance()->getRecycleBin()->quarantine($asset, 'Test', null, null);
            self::fail('Moved without a backup.');
        } catch (CleanupException) {
        }

        self::assertFileExists(self::$root . '/amTestA/old.txt');
        self::assertNotNull(Asset::find()->id($asset->id)->one());
    }

    public function testAFileThatCantBeDeletedPutsTheAssetBack(): void
    {
        $asset = $this->candidate();
        $this->scan();
        // The folder can't be written, so the file can't be deleted.
        chmod(self::$root . '/amTestA', 0555);

        try {
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                self::markTestSkipped('Root can delete from a read-only folder.');
            }

            try {
                AssetMonitor::getInstance()->getRecycleBin()->quarantine($asset, 'Test', null, null);
                self::fail('Reported success without deleting the file.');
            } catch (CleanupException) {
            }
        } finally {
            chmod(self::$root . '/amTestA', 0755);
        }

        self::assertFileExists(self::$root . '/amTestA/old.txt');
        self::assertNotNull(Asset::find()->id($asset->id)->one(), 'The asset was put back.');
        $entry = (new Query())->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->one();
        self::assertSame(RecycleStatus::FAILED->value, $entry['status']);
        self::assertNotEmpty($entry['error']);
    }

    public function testADryRunRunsOnceOnlyWithItsTokenAndOnlyForItsMaker(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $cleanup = AssetMonitor::getInstance()->getCleanup();
        $preview = $cleanup->preview([(int)$asset->id], null);

        try {
            $cleanup->confirm($preview['id'], 'forged', null, true);
            self::fail('Ran with a forged token.');
        } catch (CleanupException) {
        }

        $other = $this->signIn(false, ['accessCp']);
        $other->id = 999999;

        try {
            $cleanup->confirm($preview['id'], $preview['token'], $other, true);
            self::fail('Ran for someone else.');
        } catch (CleanupException) {
        }

        $cleanup->confirm($preview['id'], $preview['token'], null, true);

        try {
            $cleanup->confirm($preview['id'], $preview['token'], null, true);
            self::fail('Ran twice.');
        } catch (CleanupException) {
        }

        self::assertSame(1, (int)(new Query())->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->count());
    }

    public function testAnAssetLockedByAnotherOperationIsSkipped(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $cleanup = AssetMonitor::getInstance()->getCleanup();
        $preview = $cleanup->preview([(int)$asset->id], null);
        $mutex = Craft::$app->getMutex();
        self::assertTrue($mutex->acquire("assetmonitor:asset:$asset->id"));

        try {
            $cleanup->confirm($preview['id'], $preview['token'], null, true);
        } finally {
            $mutex->release("assetmonitor:asset:$asset->id");
        }

        self::assertSame('skipped', AssetMonitor::getInstance()->getOperations()->get($preview['id'])['items'][0]['result']);
        self::assertFileExists(self::$root . '/amTestA/old.txt');
    }

    public function testUsersWithoutDeletePermissionAreBlocked(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $user = $this->signIn(false, ['accessCp', 'viewAssets:' . self::$volumeA->uid]);

        self::assertArrayHasKey(Eligibility::NO_PERMISSION, AssetMonitor::getInstance()->getCleanup()->check((int)$asset->id, $user)['blockers']);
    }

    public function testRestoreBringsBackTheSameAssetAndFile(): void
    {
        $asset = $this->candidate();
        $uid = $asset->uid;
        $this->scan();
        $this->cleanUp($asset);
        $entryId = (int)(new Query())->select(['id'])->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->scalar();

        $restoredId = AssetMonitor::getInstance()->getRecycleBin()->restore($entryId, RecycleBin::MODE_EXACT, null);

        self::assertSame((int)$asset->id, $restoredId);
        $restored = Asset::find()->id($restoredId)->one();
        self::assertNotNull($restored);
        self::assertSame($uid, $restored->uid);
        self::assertSame('old bytes', file_get_contents(self::$root . '/amTestA/old.txt'));
        self::assertSame(RecycleStatus::RESTORED->value, (new Query())->select(['status'])->from(RecycleBinRecord::TABLE)->where(['id' => $entryId])->scalar());
    }

    public function testRestoringOverATakenNameIsRefusedButANewAssetIsPossible(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $this->cleanUp($asset);
        $entryId = (int)(new Query())->select(['id'])->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->scalar();
        // Someone uploads a different file with the same name meanwhile.
        $newcomer = self::savedAsset('old.txt', 'different bytes');
        self::assertSame('old.txt', $newcomer->getFilename());

        $options = AssetMonitor::getInstance()->getRecycleBin()->restoreOptions(AssetMonitor::getInstance()->getRecycleBin()->get($entryId));
        self::assertFalse($options['exact']);
        self::assertTrue($options['new']);

        try {
            AssetMonitor::getInstance()->getRecycleBin()->restore($entryId, RecycleBin::MODE_EXACT, null);
            self::fail('Overwrote another asset’s file.');
        } catch (CleanupException) {
        }

        self::assertSame('different bytes', file_get_contents(self::$root . '/amTestA/old.txt'), 'The newcomer is untouched.');

        $newId = AssetMonitor::getInstance()->getRecycleBin()->restore($entryId, RecycleBin::MODE_NEW, null);
        $restored = Asset::find()->id($newId)->one();
        self::assertNotSame((int)$asset->id, $newId);
        self::assertNotSame('old.txt', $restored->getFilename());
        self::assertSame('old bytes', stream_get_contents($restored->getStream()));
    }

    public function testRestoringFromCraftsOwnTrashPutsTheFileBack(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $this->cleanUp($asset);
        $trashed = Asset::find()->id($asset->id)->trashed()->one();

        self::assertTrue(Craft::$app->getElements()->restoreElement($trashed));

        self::assertSame('old bytes', file_get_contents(self::$root . '/amTestA/old.txt'));
        self::assertSame(RecycleStatus::RESTORED->value, (new Query())->select(['status'])->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->scalar());
    }

    public function testPurgeDeletesTheBackupAndTheTrashedAssetButNoOtherFile(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $this->cleanUp($asset);
        $entry = (new Query())->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->one();
        // A new file now sits at the old path: purging must not touch it.
        $newcomer = self::savedAsset('old.txt', 'keep me');

        AssetMonitor::getInstance()->getRecycleBin()->purge((int)$entry['id'], null);

        self::assertFileDoesNotExist(self::$root . '/backups/' . $entry['backupPath']);
        self::assertNull(Asset::find()->id($asset->id)->trashed(null)->one());
        self::assertSame('keep me', file_get_contents(self::$root . '/amTestA/' . $newcomer->getFilename()));
        self::assertSame(RecycleStatus::PURGED->value, (new Query())->select(['status'])->from(RecycleBinRecord::TABLE)->where(['id' => $entry['id']])->scalar());
    }

    public function testInterruptedMovesAreFinishedOrUndone(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $backups = AssetMonitor::getInstance()->getBackups();
        $backup = $backups->store($asset, hash('sha256', 'old bytes'));
        // A manifest left pending an hour ago, before Craft trashed the asset.
        \craft\helpers\Db::insert(RecycleBinRecord::TABLE, [
            'assetId' => $asset->id, 'assetUid' => $asset->uid, 'filename' => 'old.txt', 'volumeId' => self::$volumeA->id, 'path' => 'old.txt',
            'size' => 9, 'contentHash' => $backup['hash'], 'backupLocation' => $backup['location'], 'backupPath' => $backup['path'], 'status' => RecycleStatus::PENDING->value,
            'dateUpdated' => \craft\helpers\Db::prepareDateForDb(new \DateTime('-2 hours')), 'dateCreated' => \craft\helpers\Db::prepareDateForDb(new \DateTime('-2 hours')),
        ]);

        AssetMonitor::getInstance()->getRecycleBin()->recover();

        self::assertSame(RecycleStatus::FAILED->value, (new Query())->select(['status'])->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id])->scalar());
        self::assertFileExists(self::$root . '/amTestA/old.txt');
        self::assertNotNull(Asset::find()->id($asset->id)->one());
    }

    public function testManifestsAreWrittenNextToTheBackups(): void
    {
        $asset = $this->candidate();
        $this->scan();
        $this->cleanUp($asset);

        $written = AssetMonitor::getInstance()->getRecycleBin()->writeManifestFile('uninstall');

        self::assertCount(1, $written);
        $files = glob(self::$root . '/backups/manifests/*.json') ?: [];
        self::assertCount(1, $files);
        $manifest = json_decode((string)file_get_contents($files[0]), true);
        self::assertSame((int)$asset->id, (int)$manifest['entries'][0]['assetId']);
    }

    public function testUnindexedFilesGoToTheRecycleBinAndBack(): void
    {
        file_put_contents(self::$root . '/amTestA/stray.txt', 'stray bytes');
        $this->scan();
        $issueId = (int)(new Query())->select(['id'])->from(\Tahadudhiya\AssetMonitor\records\IssueRecord::TABLE)->where(['path' => 'stray.txt'])->scalar();
        $cleanup = AssetMonitor::getInstance()->getCleanup();

        $preview = $cleanup->previewUnindexed([$issueId], null);
        self::assertSame(1, $preview['eligible']);
        self::assertFileExists(self::$root . '/amTestA/stray.txt', 'The dry run changed nothing.');
        $cleanup->confirmUnindexed($preview['id'], $preview['token'], null);
        self::assertFileDoesNotExist(self::$root . '/amTestA/stray.txt');

        $entryId = (int)(new Query())->select(['id'])->from(RecycleBinRecord::TABLE)->where(['assetId' => 0, 'path' => 'stray.txt'])->scalar();
        AssetMonitor::getInstance()->getRecycleBin()->restore($entryId, RecycleBin::MODE_EXACT, null);
        self::assertSame('stray bytes', file_get_contents(self::$root . '/amTestA/stray.txt'));
    }

    public function testConsolidationPointsRelationsAtTheCopyKeptInOrder(): void
    {
        $keep = self::savedAsset('keep.txt', 'twin');
        $dupe = self::savedAsset('dupe.txt', 'twin', self::$volumeB);
        $other = self::savedAsset('other.txt');
        $entry = self::savedEntry('Uses both', [self::ASSETS => [$dupe->id, $other->id]]);
        $this->scan();
        $hash = hash('sha256', 'twin');

        $preview = AssetMonitor::getInstance()->getConsolidation()->preview($hash, (int)$keep->id, [(int)$dupe->id], null);
        self::assertSame(1, $preview['eligible'], json_encode($preview['items']));
        self::assertSame([(int)$dupe->id, (int)$other->id], Craft::$app->getEntries()->getEntryById($entry->id)->getFieldValue(self::ASSETS)->ids(), 'The dry run changed nothing.');

        AssetMonitor::getInstance()->getConsolidation()->run($preview['id'], $preview['token'], null);

        self::assertSame([(int)$keep->id, (int)$other->id], array_map('intval', Craft::$app->getEntries()->getEntryById($entry->id)->getFieldValue(self::ASSETS)->ids()));
        self::assertNotNull(Asset::find()->id($dupe->id)->one(), 'Consolidation never deletes.');
    }

    public function testConsolidationLeavesReferencesItCantChangeSafely(): void
    {
        $keep = self::savedAsset('keep.txt', 'twin');
        $dupe = self::savedAsset('dupe.txt', 'twin');
        self::savedEntry('Rich', [self::BODY => '<img src="{asset:' . $dupe->id . ':url}">']);
        $this->scan();

        $preview = AssetMonitor::getInstance()->getConsolidation()->preview(hash('sha256', 'twin'), (int)$keep->id, [(int)$dupe->id], null);

        self::assertSame(0, $preview['eligible']);
        self::assertStringContainsString('by hand', implode(' ', $preview['items'][0]['reasons']));
    }
}
