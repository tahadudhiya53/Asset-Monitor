<?php

namespace Tahadudhiya\AssetMonitor\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Table;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\IssueStatus;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\AuditLogRecord;
use Tahadudhiya\AssetMonitor\records\ChangeRecord;
use Tahadudhiya\AssetMonitor\records\CrawlUrlRecord;
use Tahadudhiya\AssetMonitor\records\ExportRecord;
use Tahadudhiya\AssetMonitor\records\IssueRecord;
use Tahadudhiya\AssetMonitor\records\OperationRecord;
use Tahadudhiya\AssetMonitor\records\ProtectionRecord;
use Tahadudhiya\AssetMonitor\records\RecycleBinRecord;
use Tahadudhiya\AssetMonitor\records\ScanRecord;
use Tahadudhiya\AssetMonitor\records\SnapshotRecord;
use Tahadudhiya\AssetMonitor\records\UsageRecord;

/**
 * Creates the tables Asset Monitor owns. Installing changes nothing else: no asset, file or content
 * is touched, and no scan starts.
 *
 * Rows describing a live asset cascade from Craft's `elements`, so a hard-deleted asset leaves
 * nothing behind. The recycle bin, operations and the audit log deliberately have no foreign key
 * to assets, volumes or users: they must outlive what they describe, or a backup could no longer
 * be restored and the history would lose its records.
 *
 * Uninstalling drops the tables but never deletes backup files; before it does, every recycle bin
 * manifest is written next to the backups ({@see \Tahadudhiya\AssetMonitor\services\RecycleBin::writeManifestFile()}).
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createScansTable();
        $this->createAssetsTable();
        $this->createUsagesTable();
        $this->createProtectionsTable();
        $this->createIssuesTable();
        $this->createSnapshotsTable();
        $this->createRecycleBinTable();
        $this->createOperationsTable();
        $this->createAuditLogTable();
        $this->createExportsTable();
        $this->createCrawlUrlsTable();
        $this->createChangesTable();

        return true;
    }

    public function safeDown(): bool
    {
        // Backups outlive the plugin: their manifests are written to the backup location first.
        // Only possible while the plugin is loaded (it is, when Craft uninstalls it).
        $plugin = AssetMonitor::getInstance();

        if ($plugin !== null && $this->db->tableExists(RecycleBinRecord::TABLE)) {
            try {
                $plugin->getRecycleBin()->writeManifestFile('uninstall');
            } catch (\Throwable $exception) {
                Craft::error('Asset Monitor could not write the recycle bin manifest before uninstalling: ' . $exception->getMessage(), __METHOD__);

                throw $exception;
            }
        }

        // Tables holding a foreign key go before the table it points at.
        foreach ([
            ChangeRecord::TABLE,
            CrawlUrlRecord::TABLE,
            ExportRecord::TABLE,
            AuditLogRecord::TABLE,
            OperationRecord::TABLE,
            RecycleBinRecord::TABLE,
            SnapshotRecord::TABLE,
            IssueRecord::TABLE,
            ProtectionRecord::TABLE,
            UsageRecord::TABLE,
            AssetRecord::TABLE,
            ScanRecord::TABLE,
        ] as $table) {
            $this->dropTableIfExists($table);
        }

        return true;
    }

    private function createScansTable(): void
    {
        $this->createTable(ScanRecord::TABLE, [
            'id' => $this->primaryKey(),
            'type' => $this->string(16)->notNull(),
            'status' => $this->string(16)->notNull(),
            'phase' => $this->string(16),
            // Where the current phase has got to (JSON), so a retried job resumes.
            'cursor' => $this->mediumText(),
            // Volume IDs or asset IDs the scan is limited to (JSON); empty means everything.
            'scope' => $this->mediumText(),
            'userId' => $this->integer(),
            'totalItems' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'processedItems' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            // Each usage detector's outcome (JSON: handle => DetectorStatus).
            'detectors' => $this->text(),
            // Template queries whose result can't be resolved (JSON: volume ID or "*" => location).
            'dynamicReferences' => $this->text(),
            // A fingerprint of the source files the template detector read, to tell when they change.
            'sourceFingerprint' => $this->char(40),
            'warnings' => $this->text(),
            'warningCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'errorCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'error' => $this->text(),
            'attempts' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'cancelRequested' => $this->boolean()->notNull()->defaultValue(false),
            'summary' => $this->text(),
            'startedAt' => $this->dateTime(),
            'completedAt' => $this->dateTime(),
            'durationSeconds' => $this->integer()->unsigned(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, ScanRecord::TABLE, ['status']);
        $this->createIndex(null, ScanRecord::TABLE, ['type', 'status', 'completedAt']);
        $this->createIndex(null, ScanRecord::TABLE, ['dateCreated']);
        $this->addForeignKey(null, ScanRecord::TABLE, ['userId'], Table::USERS, ['id'], 'SET NULL');
    }

    private function createAssetsTable(): void
    {
        $this->createTable(AssetRecord::TABLE, [
            'assetId' => $this->integer()->notNull(),
            'volumeId' => $this->integer()->notNull(),
            'folderId' => $this->integer(),
            'extension' => $this->string(32)->notNull()->defaultValue(''),
            'kind' => $this->string(50)->notNull()->defaultValue('unknown'),
            'size' => $this->bigInteger(),
            // Craft's own dates when last scanned: a later change makes the result stale.
            'assetDateModified' => $this->dateTime(),
            'assetDateUpdated' => $this->dateTime(),
            'usageStatus' => $this->string(16)->notNull()->defaultValue(UsageStatus::NOT_SCANNED->value),
            'reasonCode' => $this->string(32),
            'reasonParams' => $this->text(),
            // Distinct places it is referenced from, at any confidence, and from live content only.
            'usageCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'liveUsageCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'fileStatus' => $this->string(16)->notNull()->defaultValue(FileStatus::NOT_CHECKED->value),
            'fileError' => $this->string(255),
            'fileCheckedAt' => $this->dateTime(),
            // SHA-256 of the file's content, with the size and date it was computed for.
            'contentHash' => $this->char(64),
            'hashSize' => $this->bigInteger(),
            'hashDateModified' => $this->dateTime(),
            'hashedAt' => $this->dateTime(),
            'hashError' => $this->string(255),
            'isDuplicate' => $this->boolean()->notNull()->defaultValue(false),
            'isOversized' => $this->boolean()->notNull()->defaultValue(false),
            'isEmpty' => $this->boolean()->notNull()->defaultValue(false),
            'unexpectedExtension' => $this->boolean()->notNull()->defaultValue(false),
            // Protection when last classified; cleanup always checks the rules again.
            'isProtected' => $this->boolean()->notNull()->defaultValue(false),
            'scanFailed' => $this->boolean()->notNull()->defaultValue(false),
            'warnings' => $this->text(),
            // Whether the classification came from a scan whose every required detector completed.
            'detectorsComplete' => $this->boolean()->notNull()->defaultValue(false),
            // Something changed after the last scan (Craft events); cleanup waits for a rescan.
            'stale' => $this->boolean()->notNull()->defaultValue(false),
            'staleSince' => $this->dateTime(),
            'scanId' => $this->integer(),
            'dateScanned' => $this->dateTime(),
            'dateClassified' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[assetId]])',
        ]);

        $this->createIndex(null, AssetRecord::TABLE, ['usageStatus', 'volumeId']);
        $this->createIndex(null, AssetRecord::TABLE, ['volumeId']);
        $this->createIndex(null, AssetRecord::TABLE, ['contentHash']);
        $this->createIndex(null, AssetRecord::TABLE, ['size']);
        $this->createIndex(null, AssetRecord::TABLE, ['isDuplicate']);
        $this->createIndex(null, AssetRecord::TABLE, ['isOversized']);
        $this->createIndex(null, AssetRecord::TABLE, ['fileStatus']);
        $this->createIndex(null, AssetRecord::TABLE, ['stale']);
        $this->createIndex(null, AssetRecord::TABLE, ['dateScanned']);
        $this->createIndex(null, AssetRecord::TABLE, ['extension']);
        $this->addForeignKey(null, AssetRecord::TABLE, ['assetId'], Table::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, AssetRecord::TABLE, ['volumeId'], Table::VOLUMES, ['id'], 'CASCADE');
        $this->addForeignKey(null, AssetRecord::TABLE, ['scanId'], ScanRecord::TABLE, ['id'], 'SET NULL');
    }

    private function createUsagesTable(): void
    {
        $this->createTable(UsageRecord::TABLE, [
            'id' => $this->primaryKey(),
            // A hash of what identifies the reference, unique, so a rescan updates rather than duplicates.
            'usageKey' => $this->char(40)->notNull(),
            'assetId' => $this->integer()->notNull(),
            'sourceType' => $this->string(16)->notNull(),
            'detector' => $this->string(64)->notNull(),
            'method' => $this->string(32)->notNull(),
            'confidence' => $this->string(8)->notNull(),
            'sourceState' => $this->string(16)->notNull(),
            'sourceElementId' => $this->integer(),
            // The top-level element a nested element belongs to (an entry for a Matrix block).
            'rootElementId' => $this->integer(),
            'sourceSiteId' => $this->integer(),
            // No foreign key: a deleted field only means the next scan finds nothing there.
            'fieldId' => $this->integer(),
            'fieldHandle' => $this->string(64),
            'fieldName' => $this->string(255),
            // A template path and line, or a page URL. Never file contents.
            'location' => $this->string(500),
            // A short, non-sensitive description of how it was found, such as "craft.assets().filename()".
            'context' => $this->string(255),
            'scanId' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            // When this reference was last detected.
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, UsageRecord::TABLE, ['usageKey'], true);
        $this->createIndex(null, UsageRecord::TABLE, ['assetId', 'sourceState']);
        $this->createIndex(null, UsageRecord::TABLE, ['sourceElementId']);
        $this->createIndex(null, UsageRecord::TABLE, ['detector', 'dateUpdated']);
        $this->addForeignKey(null, UsageRecord::TABLE, ['assetId'], Table::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, UsageRecord::TABLE, ['sourceElementId'], Table::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, UsageRecord::TABLE, ['rootElementId'], Table::ELEMENTS, ['id'], 'SET NULL');
        $this->addForeignKey(null, UsageRecord::TABLE, ['sourceSiteId'], Table::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, UsageRecord::TABLE, ['scanId'], ScanRecord::TABLE, ['id'], 'SET NULL');
    }

    private function createProtectionsTable(): void
    {
        $this->createTable(ProtectionRecord::TABLE, [
            'id' => $this->primaryKey(),
            'type' => $this->string(16)->notNull(),
            'assetId' => $this->integer(),
            'volumeId' => $this->integer(),
            'folderId' => $this->integer(),
            'pattern' => $this->string(255),
            'category' => $this->string(32)->notNull(),
            'reason' => $this->text(),
            'expiresAt' => $this->dateTime(),
            'enabled' => $this->boolean()->notNull()->defaultValue(true),
            'createdById' => $this->integer(),
            'updatedById' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, ProtectionRecord::TABLE, ['type', 'enabled']);
        $this->createIndex(null, ProtectionRecord::TABLE, ['assetId']);
        $this->addForeignKey(null, ProtectionRecord::TABLE, ['assetId'], Table::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, ProtectionRecord::TABLE, ['volumeId'], Table::VOLUMES, ['id'], 'CASCADE');
        $this->addForeignKey(null, ProtectionRecord::TABLE, ['folderId'], Table::VOLUMEFOLDERS, ['id'], 'CASCADE');
        $this->addForeignKey(null, ProtectionRecord::TABLE, ['createdById'], Table::USERS, ['id'], 'SET NULL');
        $this->addForeignKey(null, ProtectionRecord::TABLE, ['updatedById'], Table::USERS, ['id'], 'SET NULL');
    }

    private function createIssuesTable(): void
    {
        $this->createTable(IssueRecord::TABLE, [
            'id' => $this->primaryKey(),
            'issueKey' => $this->char(40)->notNull(),
            'type' => $this->string(32)->notNull(),
            'volumeId' => $this->integer(),
            'path' => $this->text(),
            'size' => $this->bigInteger(),
            'fileDateModified' => $this->dateTime(),
            'detail' => $this->string(255),
            'location' => $this->string(500),
            'status' => $this->string(16)->notNull()->defaultValue(IssueStatus::OPEN->value),
            'scanId' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, IssueRecord::TABLE, ['issueKey'], true);
        $this->createIndex(null, IssueRecord::TABLE, ['type', 'status']);
        $this->createIndex(null, IssueRecord::TABLE, ['volumeId']);
        $this->addForeignKey(null, IssueRecord::TABLE, ['volumeId'], Table::VOLUMES, ['id'], 'CASCADE');
        $this->addForeignKey(null, IssueRecord::TABLE, ['scanId'], ScanRecord::TABLE, ['id'], 'SET NULL');
    }

    private function createSnapshotsTable(): void
    {
        $this->createTable(SnapshotRecord::TABLE, [
            'id' => $this->primaryKey(),
            'dateTaken' => $this->date()->notNull(),
            'assetCount' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'totalBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'usedBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'unusedBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'uncertainBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'duplicateBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'protectedBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'oversizedBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'recycleBinBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'reclaimedBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'unindexedBytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'transformBytes' => $this->bigInteger(),
            'byVolume' => $this->text(),
            'byKind' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // One per day: a later snapshot that day replaces it.
        $this->createIndex(null, SnapshotRecord::TABLE, ['dateTaken'], true);
    }

    private function createRecycleBinTable(): void
    {
        $this->createTable(RecycleBinRecord::TABLE, [
            'id' => $this->primaryKey(),
            // No foreign keys: the manifest must outlive the asset, its volume and its folder.
            'assetId' => $this->integer()->notNull(),
            'assetUid' => $this->char(36)->notNull(),
            'filename' => $this->string(255)->notNull(),
            'title' => $this->string(255),
            'volumeId' => $this->integer()->notNull(),
            'volumeHandle' => $this->string(255),
            'volumeName' => $this->string(255),
            'folderId' => $this->integer(),
            'folderPath' => $this->text(),
            'path' => $this->text()->notNull(),
            'kind' => $this->string(50),
            'size' => $this->bigInteger()->notNull()->defaultValue(0),
            'contentHash' => $this->char(64)->notNull(),
            'metadata' => $this->text(),
            'fieldValues' => $this->text(),
            'backupLocation' => $this->string(255)->notNull(),
            'backupPath' => $this->string(500)->notNull(),
            'status' => $this->string(16)->notNull(),
            'reason' => $this->text(),
            'deletedById' => $this->integer(),
            'deletedByName' => $this->string(255),
            'dateDeleted' => $this->dateTime(),
            'expiresAt' => $this->dateTime(),
            'restoredAt' => $this->dateTime(),
            'restoredById' => $this->integer(),
            'restoredAssetId' => $this->integer(),
            'restoreMode' => $this->string(16),
            'purgedAt' => $this->dateTime(),
            'purgedById' => $this->integer(),
            'operationId' => $this->integer(),
            'error' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, RecycleBinRecord::TABLE, ['status']);
        $this->createIndex(null, RecycleBinRecord::TABLE, ['assetId']);
        $this->createIndex(null, RecycleBinRecord::TABLE, ['expiresAt']);
        $this->createIndex(null, RecycleBinRecord::TABLE, ['volumeId']);
    }

    private function createOperationsTable(): void
    {
        $this->createTable(OperationRecord::TABLE, [
            'id' => $this->primaryKey(),
            'type' => $this->string(24)->notNull(),
            'status' => $this->string(16)->notNull(),
            'dryRun' => $this->boolean()->notNull()->defaultValue(true),
            'userId' => $this->integer(),
            'userName' => $this->string(255),
            // Confirms the run is of exactly this dry run (hash of its ID, items and a secret).
            'token' => $this->char(40),
            // The items (JSON): asset IDs, recycle bin IDs or a duplicate group.
            'targets' => $this->mediumText(),
            // Each item's eligibility and then its result (JSON).
            'items' => $this->mediumText(),
            'totalItems' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'succeeded' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'failed' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'skipped' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'bytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'reason' => $this->text(),
            'error' => $this->text(),
            'expiresAt' => $this->dateTime(),
            'startedAt' => $this->dateTime(),
            'completedAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, OperationRecord::TABLE, ['type', 'status']);
        $this->createIndex(null, OperationRecord::TABLE, ['userId']);
        $this->createIndex(null, OperationRecord::TABLE, ['dateCreated']);
    }

    private function createAuditLogTable(): void
    {
        $this->createTable(AuditLogRecord::TABLE, [
            'id' => $this->primaryKey(),
            'action' => $this->string(48)->notNull(),
            'status' => $this->string(16)->notNull(),
            // No foreign keys, and the user's name is kept: the record must survive what it names.
            'userId' => $this->integer(),
            'userName' => $this->string(255),
            'assetId' => $this->integer(),
            'volumeId' => $this->integer(),
            'operationId' => $this->integer(),
            'scanId' => $this->integer(),
            'bytes' => $this->bigInteger(),
            'message' => $this->string(500)->notNull(),
            'details' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, AuditLogRecord::TABLE, ['dateCreated']);
        $this->createIndex(null, AuditLogRecord::TABLE, ['action', 'dateCreated']);
        $this->createIndex(null, AuditLogRecord::TABLE, ['userId']);
        $this->createIndex(null, AuditLogRecord::TABLE, ['status']);
        $this->createIndex(null, AuditLogRecord::TABLE, ['volumeId']);
        $this->createIndex(null, AuditLogRecord::TABLE, ['assetId']);
    }

    private function createExportsTable(): void
    {
        $this->createTable(ExportRecord::TABLE, [
            'id' => $this->primaryKey(),
            'type' => $this->string(24)->notNull(),
            'status' => $this->string(16)->notNull(),
            'userId' => $this->integer()->notNull(),
            'filters' => $this->text(),
            'filename' => $this->string(255),
            // Relative to the private exports directory. Never served from a public URL.
            'path' => $this->string(500),
            'size' => $this->bigInteger(),
            'rowCount' => $this->integer()->unsigned(),
            'error' => $this->text(),
            'expiresAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, ExportRecord::TABLE, ['userId', 'status']);
        $this->createIndex(null, ExportRecord::TABLE, ['expiresAt']);
        $this->addForeignKey(null, ExportRecord::TABLE, ['userId'], Table::USERS, ['id'], 'CASCADE');
    }

    private function createCrawlUrlsTable(): void
    {
        $this->createTable(CrawlUrlRecord::TABLE, [
            'id' => $this->primaryKey(),
            'scanId' => $this->integer()->notNull(),
            'urlHash' => $this->char(40)->notNull(),
            'url' => $this->text()->notNull(),
            'depth' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'status' => $this->string(16)->notNull(),
            'httpStatus' => $this->smallInteger(),
            'error' => $this->string(255),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, CrawlUrlRecord::TABLE, ['scanId', 'urlHash'], true);
        $this->createIndex(null, CrawlUrlRecord::TABLE, ['scanId', 'status']);
        $this->addForeignKey(null, CrawlUrlRecord::TABLE, ['scanId'], ScanRecord::TABLE, ['id'], 'CASCADE');
    }

    private function createChangesTable(): void
    {
        $this->createTable(ChangeRecord::TABLE, [
            'id' => $this->primaryKey(),
            // No foreign key: a deleted element still has references to forget.
            'elementId' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, ChangeRecord::TABLE, ['elementId'], true);
    }
}
