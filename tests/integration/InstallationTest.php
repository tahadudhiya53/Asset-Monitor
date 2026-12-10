<?php

namespace Tahadudhiya\AssetMonitor\Tests\integration;

use Craft;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\AssetMonitor;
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
 * The installed schema. (Installing, uninstalling and reinstalling on the host is checked by
 * hand: MySQL commits DDL at once, so it can't run inside a rolled-back test.)
 */
class InstallationTest extends TestCase
{
    public function testThePluginIsInstalledWithEveryTable(): void
    {
        self::assertInstanceOf(AssetMonitor::class, AssetMonitor::getInstance());
        $db = Craft::$app->getDb();

        foreach ([AssetRecord::TABLE, UsageRecord::TABLE, ScanRecord::TABLE, ProtectionRecord::TABLE, IssueRecord::TABLE, SnapshotRecord::TABLE, RecycleBinRecord::TABLE, OperationRecord::TABLE, AuditLogRecord::TABLE, ExportRecord::TABLE, CrawlUrlRecord::TABLE, ChangeRecord::TABLE] as $table) {
            self::assertTrue($db->tableExists($table), $table);
        }
    }

    public function testRecordsThatMustOutliveAssetsHaveNoCascadingForeignKeys(): void
    {
        $db = Craft::$app->getDb();

        foreach ([RecycleBinRecord::TABLE, AuditLogRecord::TABLE, OperationRecord::TABLE] as $table) {
            self::assertSame([], $db->getSchema()->getTableSchema($table)->foreignKeys, "$table must survive what it describes.");
        }

        // Rows describing live assets do cascade, so a hard-deleted asset leaves nothing behind.
        $assetKeys = $db->getSchema()->getTableSchema(AssetRecord::TABLE)->foreignKeys;
        self::assertNotEmpty($assetKeys);
    }

    public function testEveryPermissionIsRegistered(): void
    {
        $all = Craft::$app->getUserPermissions()->getAllPermissions();
        $flat = json_encode($all);

        foreach ((new \ReflectionClass(AssetMonitor::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'PERMISSION_')) {
                self::assertStringContainsString(strtolower($value), strtolower((string)$flat), $name);
            }
        }
    }
}
