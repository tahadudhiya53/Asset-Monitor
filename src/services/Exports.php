<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\StringHelper;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportStatus;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\helpers\CsvCell;
use Tahadudhiya\AssetMonitor\helpers\PathGuard;
use Tahadudhiya\AssetMonitor\jobs\ExportJob;
use Tahadudhiya\AssetMonitor\records\ExportRecord;
use Tahadudhiya\AssetMonitor\records\RecycleBinRecord;
use yii\base\Component;

/**
 * CSV and ZIP exports. Rows are read in batches and written to a stream, so memory doesn't grow
 * with the export; small CSVs download at once, larger ones and every ZIP are prepared in the queue
 * and kept privately (`storage/asset-monitor/exports`) until they expire, downloadable only by the
 * person who asked for them.
 *
 * Every cell goes through {@see CsvCell::escape()} (no spreadsheet formulas). Every row is limited
 * to what the user may see, by the same queries the pages use.
 */
class Exports extends Component
{
    private const BATCH = 500;

    public function directory(): string
    {
        return rtrim((string)Craft::getAlias('@storage'), '/\\') . DIRECTORY_SEPARATOR . 'asset-monitor' . DIRECTORY_SEPARATOR . 'exports';
    }

    /**
     * About how many rows a CSV export would have.
     *
     * @param array<string, mixed> $filters
     */
    public function count(ExportType $type, array $filters, ?User $user): int
    {
        return match ($type) {
            ExportType::INVENTORY, ExportType::UNUSED, ExportType::MISSING, ExportType::OVERSIZED => (int)$this->assetQuery($type, $filters, $user)->count('[[assets.id]]'),
            ExportType::DUPLICATES => (int)AssetMonitor::getInstance()->getHashes()->groupsQuery($user)->count() * 2,
            ExportType::USAGE => (int)AssetMonitor::getInstance()->getUsages()->listQuery($filters, $user)->count(),
            ExportType::UNINDEXED => (int)AssetMonitor::getInstance()->getIssues()->query(IssueType::UNINDEXED, $user)->count(),
            ExportType::CLEANUP_HISTORY => (int)$this->recycleQuery($user)->count(),
            ExportType::SCAN_HISTORY => (int)AssetMonitor::getInstance()->getScans()->historyQuery()->count(),
            ExportType::AUDIT_LOG => (int)AssetMonitor::getInstance()->getAuditLog()->query($filters)->count(),
            ExportType::STORAGE => 200,
            ExportType::ZIP => 0,
        };
    }

    /**
     * Writes a CSV export to a stream: a UTF-8 BOM (for Excel), the header, then the rows.
     *
     * @param resource $handle
     * @param array<string, mixed> $filters
     * @return int Rows written.
     */
    public function writeCsv(ExportType $type, array $filters, ?User $user, $handle): int
    {
        $limit = AssetMonitor::getInstance()->getSettings()->maxExportRows;
        fwrite($handle, "\u{FEFF}");
        $written = 0;

        foreach ($this->rows($type, $filters, $user) as $row) {
            if ($written > $limit) {
                break;
            }

            fputcsv($handle, CsvCell::row($row), ',', '"', '');
            $written++;
        }

        return max(0, $written - 1);
    }

    /**
     * The header, then each row.
     *
     * @param array<string, mixed> $filters
     * @return \Generator<int, list<mixed>>
     */
    private function rows(ExportType $type, array $filters, ?User $user): \Generator
    {
        $plugin = AssetMonitor::getInstance();
        $volumes = Craft::$app->getVolumes();
        $volumeName = static fn(mixed $id): string => $id !== null ? ($volumes->getVolumeById((int)$id)->name ?? (string)$id) : '';

        switch ($type) {
            case ExportType::INVENTORY:
            case ExportType::UNUSED:
            case ExportType::MISSING:
            case ExportType::OVERSIZED:
                yield ['Asset ID', 'Filename', 'Volume', 'Folder', 'Kind', 'Extension', 'Size (bytes)', 'Usage status', 'Reason', 'References (current content)', 'References (all)', 'Protected', 'Duplicate', 'Oversized', 'File status', 'Date created', 'Date modified', 'Last scanned', 'URL'];

                foreach ($this->assetQuery($type, $filters, $user)->select(AssetList::COLUMNS)->orderBy(['assets.id' => SORT_ASC])->batch(self::BATCH) as $batch) {
                    $assets = Asset::find()->id(array_column($batch, 'id'))->status(null)->site('*')->unique()->indexBy('id')->all();

                    foreach ($batch as $row) {
                        $url = null;

                        try {
                            $url = ($assets[(int)$row['id']] ?? null)?->getUrl();
                        } catch (\Throwable) {
                        }

                        yield [
                            (int)$row['id'], $row['filename'], $volumeName($row['volumeId']), '/' . ($row['folderPath'] ?? ''), $row['kind'], $row['extension'], (int)$row['size'],
                            (UsageStatus::tryFrom((string)$row['usageStatus']) ?? UsageStatus::NOT_SCANNED)->label(),
                            Classification::reasonText($row['reasonCode'], $row['reasonParams']),
                            (int)$row['liveUsageCount'], (int)$row['usageCount'], (bool)$row['isProtected'], (bool)$row['isDuplicate'], (bool)$row['isOversized'],
                            (FileStatus::tryFrom((string)$row['fileStatus']) ?? FileStatus::NOT_CHECKED)->label(),
                            $row['dateCreated'], $row['dateModified'], $row['dateScanned'],
                            // Only plain public URLs: never anything signed.
                            $url !== null && !str_contains($url, '?') ? $url : null,
                        ];
                    }
                }
                break;

            case ExportType::DUPLICATES:
                yield ['Group (SHA-256)', 'Copies', 'Asset ID', 'Filename', 'Volume', 'Folder', 'Size (bytes)', 'Usage status', 'References (current content)', 'Protected', 'Suggested to keep', 'Potential savings (bytes)'];

                foreach ($plugin->getHashes()->groupsQuery($user)->orderBy(['savings' => SORT_DESC])->batch(100) as $groups) {
                    foreach ($groups as $groupRow) {
                        $group = $plugin->getHashes()->group((string)$groupRow['contentHash'], $user);

                        foreach ($group['members'] as $member) {
                            /** @var Asset $asset */
                            $asset = $member['asset'];
                            yield [
                                $groupRow['contentHash'], count($group['members']), (int)$member['assetId'], $asset->getFilename(), $volumeName($member['volumeId']), '/' . $asset->folderPath, (int)$member['size'],
                                (UsageStatus::tryFrom((string)$member['usageStatus']) ?? UsageStatus::NOT_SCANNED)->label(), (int)$member['liveUsageCount'], (bool)$member['isProtected'],
                                (int)$member['assetId'] === $group['primaryId'], $group['savings'],
                            ];
                        }
                    }
                }
                break;

            case ExportType::STORAGE:
                $storage = $plugin->getStorage();
                $totals = $storage->totals($user);
                yield ['Group', 'Name', 'Assets', 'Bytes'];
                yield ['Total', 'All assets', $totals['assets'], $totals['bytes']];

                foreach (UsageStatus::cases() as $status) {
                    yield ['Usage status', $status->label(), $totals['counts'][$status->value] ?? 0, $totals['statusBytes'][$status->value] ?? 0];
                }

                yield ['Overlapping view', 'Duplicates', $totals['duplicates']['count'], $totals['duplicates']['bytes']];
                yield ['Overlapping view', 'Duplicate savings', '', $totals['duplicates']['savings']];
                yield ['Overlapping view', 'Protected', $totals['protected']['count'], $totals['protected']['bytes']];
                yield ['Overlapping view', 'Oversized', $totals['oversized']['count'], $totals['oversized']['bytes']];
                yield ['Savings', 'Potential (unused, not protected)', '', $totals['potentialSavings']];
                yield ['Recycle bin', 'Backups kept', $totals['recycleBin']['count'], $totals['recycleBin']['backupBytes']];
                yield ['Recycle bin', 'Original storage removed', '', $totals['recycleBin']['removedBytes']];
                yield ['Recycle bin', 'Net reclaimed (permanently deleted)', '', $totals['recycleBin']['netBytes']];

                foreach (['volume' => 'Volume', 'kind' => 'Kind', 'extension' => 'Extension', 'folder' => 'Folder'] as $by => $label) {
                    foreach ($storage->breakdown($by, $user, 100) as $row) {
                        yield [$label, $row['label'], $row['count'], $row['bytes']];
                    }
                }
                break;

            case ExportType::USAGE:
                yield ['Asset ID', 'Filename', 'Source', 'Content state', 'Confidence', 'Method', 'Detector', 'Element ID', 'Top-level element ID', 'Field', 'Site ID', 'Location', 'Last detected'];

                foreach ($plugin->getUsages()->listQuery($filters, $user)->select(['usages.*', 'assets.filename'])->orderBy(['usages.id' => SORT_ASC])->batch(self::BATCH) as $batch) {
                    foreach ($batch as $row) {
                        yield [(int)$row['assetId'], $row['filename'], $row['sourceType'], $row['sourceState'], $row['confidence'], $row['method'], $row['detector'], $row['sourceElementId'], $row['rootElementId'], $row['fieldName'], $row['sourceSiteId'], $row['location'], $row['dateUpdated']];
                    }
                }
                break;

            case ExportType::UNINDEXED:
                yield ['Volume', 'Path', 'Size (bytes)', 'File date', 'Status', 'Last seen'];

                foreach ($plugin->getIssues()->query(IssueType::UNINDEXED, $user)->orderBy(['issues.id' => SORT_ASC])->batch(self::BATCH) as $batch) {
                    foreach ($batch as $row) {
                        yield [$volumeName($row['volumeId']), $row['path'], $row['size'], $row['fileDateModified'], $row['status'], $row['dateUpdated']];
                    }
                }
                break;

            case ExportType::CLEANUP_HISTORY:
                yield ['Item', 'Asset ID', 'Filename', 'Volume', 'Path', 'Size (bytes)', 'SHA-256', 'Status', 'Reason', 'Moved by', 'Moved', 'Expires', 'Restored', 'Restore mode', 'Restored asset ID', 'Permanently deleted', 'Note'];

                foreach ($this->recycleQuery($user)->orderBy(['id' => SORT_ASC])->batch(self::BATCH) as $batch) {
                    foreach ($batch as $row) {
                        yield [(int)$row['id'], (int)$row['assetId'], $row['filename'], $row['volumeName'], $row['path'], (int)$row['size'], $row['contentHash'], $row['status'], $row['reason'], $row['deletedByName'], $row['dateDeleted'], $row['expiresAt'], $row['restoredAt'], $row['restoreMode'], $row['restoredAssetId'], $row['purgedAt'], $row['error']];
                    }
                }
                break;

            case ExportType::SCAN_HISTORY:
                yield ['Scan', 'Type', 'Status', 'Assets', 'Warnings', 'Errors', 'Started', 'Completed', 'Duration (s)', 'Error'];

                foreach ($plugin->getScans()->historyQuery()->orderBy(['id' => SORT_DESC])->batch(self::BATCH) as $batch) {
                    foreach ($batch as $row) {
                        yield [(int)$row['id'], $row['type'], $row['status'], (int)$row['processedItems'], (int)$row['warningCount'], (int)$row['errorCount'], $row['startedAt'], $row['completedAt'], $row['durationSeconds'], $row['error']];
                    }
                }
                break;

            case ExportType::AUDIT_LOG:
                yield ['Date', 'Action', 'Status', 'User', 'Asset ID', 'Volume', 'Operation', 'Scan', 'Bytes', 'Message', 'Details'];

                foreach ($plugin->getAuditLog()->query($filters)->orderBy(['id' => SORT_DESC])->batch(self::BATCH) as $batch) {
                    foreach ($batch as $row) {
                        yield [$row['dateCreated'], $row['action'], $row['status'], $row['userName'], $row['assetId'], $volumeName($row['volumeId']), $row['operationId'], $row['scanId'], $row['bytes'], $row['message'], $row['details']];
                    }
                }
                break;

            case ExportType::ZIP:
                break;
        }
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function assetQuery(ExportType $type, array $filters, ?User $user): Query
    {
        $criteria = match ($type) {
            ExportType::UNUSED => ['usage' => UsageStatus::UNUSED->value] + $filters,
            ExportType::MISSING => ['health' => 'missing'] + $filters,
            ExportType::OVERSIZED => ['health' => 'oversized'] + $filters,
            default => $filters,
        };

        return AssetMonitor::getInstance()->getAssetList()->query($criteria, $user);
    }

    private function recycleQuery(?User $user): Query
    {
        $query = (new Query())->from(RecycleBinRecord::TABLE);

        if ($user !== null && !$user->admin) {
            $query->where(['volumeId' => AssetMonitor::getInstance()->getAccess()->viewableVolumeIds($user) ?: [0]]);
        }

        return $query;
    }

    /**
     * Queues an export to be prepared in the background.
     *
     * @param array<string, mixed> $filters
     */
    public function queue(ExportType $type, array $filters, User $user): int
    {
        Db::insert(ExportRecord::TABLE, [
            'type' => $type->value,
            'status' => ExportStatus::QUEUED->value,
            'userId' => $user->id,
            'filters' => Json::encode(self::serializableFilters($filters)),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(ExportRecord::TABLE);
        Queue::push(new ExportJob(['exportId' => $id]));

        return $id;
    }

    /**
     * Prepares a queued export: writes it to the private exports directory.
     */
    public function prepare(int $id): void
    {
        $export = (new Query())->from(ExportRecord::TABLE)->where(['id' => $id])->one();

        if (!$export || $export['status'] !== ExportStatus::QUEUED->value) {
            return;
        }

        $user = User::find()->id((int)$export['userId'])->status(null)->one();
        $type = ExportType::from((string)$export['type']);
        $filters = self::restoreFilters((array)(Json::decodeIfJson((string)$export['filters']) ?: []));
        $directory = $this->directory();
        FileHelper::createDirectory($directory);
        $name = StringHelper::UUID() . ($type === ExportType::ZIP ? '.zip' : '.csv');
        $path = $directory . DIRECTORY_SEPARATOR . $name;

        try {
            if ($user === null) {
                throw new CleanupException('The person who asked for the export no longer exists.');
            }

            if ($type === ExportType::ZIP) {
                $rows = $this->writeZip(array_map('intval', (array)($filters['assetIds'] ?? [])), $user, $path);
            } else {
                $handle = fopen($path, 'wb');

                if ($handle === false) {
                    throw new CleanupException('The export file could not be created.');
                }

                try {
                    $rows = $this->writeCsv($type, $filters, $user, $handle);
                } finally {
                    fclose($handle);
                }
            }

            Db::update(ExportRecord::TABLE, [
                'status' => ExportStatus::READY->value,
                'filename' => 'asset-monitor-' . $type->value . '-' . date('Y-m-d-His') . ($type === ExportType::ZIP ? '.zip' : '.csv'),
                'path' => $name,
                'size' => (int)@filesize($path),
                'rowCount' => $rows,
                'expiresAt' => Db::prepareDateForDb((new DateTime())->modify('+' . AssetMonitor::getInstance()->getSettings()->exportRetentionDays . ' days')),
            ], ['id' => $id]);
            AssetMonitor::getInstance()->getAuditLog()->log('export', 'success', Craft::t('asset-monitor', '{type} export prepared ({count, number} rows).', ['type' => $type->label(), 'count' => $rows]), ['exportId' => $id], user: $user);
        } catch (\Throwable $exception) {
            @unlink($path);
            Db::update(ExportRecord::TABLE, ['status' => ExportStatus::FAILED->value, 'error' => mb_substr(Inventory::safeMessage($exception), 0, 1000)], ['id' => $id]);
            AssetMonitor::getInstance()->getAuditLog()->log('export', 'failed', Craft::t('asset-monitor', '{type} export failed: {error}', ['type' => $type->label(), 'error' => Inventory::safeMessage($exception)]), ['exportId' => $id], user: $user);
        }
    }

    /**
     * Writes the chosen assets' files to a ZIP archive: only assets the user may view, within the
     * file and size limits, with unique, safe names inside the archive.
     *
     * @param list<int> $assetIds
     * @return int Files added.
     * @throws CleanupException when over a limit.
     */
    public function writeZip(array $assetIds, User $user, string $path): int
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new CleanupException(Craft::t('asset-monitor', 'PHP’s zip extension is needed for ZIP exports.'));
        }

        $settings = AssetMonitor::getInstance()->getSettings();
        $assetIds = array_slice(array_values(array_unique($assetIds)), 0, $settings->maxZipFiles + 1);

        if (count($assetIds) > $settings->maxZipFiles) {
            throw new CleanupException(Craft::t('asset-monitor', 'At most {max, number} files can be exported at once.', ['max' => $settings->maxZipFiles]));
        }

        $assets = array_values(array_filter(
            Asset::find()->id($assetIds)->status(null)->site('*')->unique()->all(),
            static fn(Asset $asset): bool => Craft::$app->getElements()->canView($asset, $user),
        ));
        $total = array_sum(array_map(static fn(Asset $asset): int => (int)$asset->size, $assets));

        if ($total > $settings->maxZipMb * 1024 * 1024) {
            throw new CleanupException(Craft::t('asset-monitor', 'The files are larger than the {max, number} MB export limit.', ['max' => $settings->maxZipMb]));
        }

        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new CleanupException(Craft::t('asset-monitor', 'The ZIP file could not be created.'));
        }

        $temp = [];
        $names = [];
        $added = 0;

        try {
            foreach ($assets as $asset) {
                $name = self::uniqueName($asset->getVolume()->handle . '/' . Backups::safeName($asset->getFilename()), $names);

                if (!PathGuard::isSafeRelativePath($name)) {
                    continue;
                }

                try {
                    $copy = $asset->getCopyOfFile();
                } catch (\Throwable $exception) {
                    Craft::warning("Asset Monitor left asset $asset->id out of a ZIP export: " . $exception->getMessage(), __METHOD__);
                    continue;
                }

                $temp[] = $copy;
                $zip->addFile($copy, $name);
                $added++;
            }

            $zip->close();
        } finally {
            foreach ($temp as $file) {
                @unlink($file);
            }
        }

        return $added;
    }

    /**
     * A name not used yet in the archive: "photo.jpg", then "photo (2).jpg".
     *
     * @param array<string, true> $names
     */
    public static function uniqueName(string $name, array &$names): string
    {
        $candidate = $name;
        $info = pathinfo($name);
        $base = ($info['dirname'] !== '.' ? $info['dirname'] . '/' : '') . $info['filename'];
        $ext = isset($info['extension']) ? '.' . $info['extension'] : '';

        for ($i = 2; isset($names[strtolower($candidate)]); $i++) {
            $candidate = "$base ($i)$ext";
        }

        $names[strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * An export the user may download, or null.
     *
     * @return array<string, mixed>|null
     */
    public function downloadable(int $id, User $user): ?array
    {
        $export = (new Query())->from(ExportRecord::TABLE)->where(['id' => $id])->one();

        if (!$export || (int)$export['userId'] !== (int)$user->id || $export['status'] !== ExportStatus::READY->value) {
            return null;
        }

        if ($export['expiresAt'] !== null && strtotime($export['expiresAt'] . ' UTC') < time()) {
            return null;
        }

        $path = $this->directory() . DIRECTORY_SEPARATOR . basename((string)$export['path']);

        return is_file($path) ? $export + ['fullPath' => $path] : null;
    }

    /**
     * The user's own exports, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(User $user, int $limit = 50): array
    {
        return (new Query())->from(ExportRecord::TABLE)->where(['userId' => $user->id])->orderBy(['id' => SORT_DESC])->limit($limit)->all();
    }

    /** Removes expired exports and their files. */
    public function pruneExpired(): int
    {
        $rows = (new Query())->from(ExportRecord::TABLE)->where(['<', 'expiresAt', Db::prepareDateForDb(new DateTime())])->all();

        foreach ($rows as $row) {
            if ($row['path']) {
                @unlink($this->directory() . DIRECTORY_SEPARATOR . basename((string)$row['path']));
            }
        }

        if ($rows !== []) {
            Db::update(ExportRecord::TABLE, ['status' => ExportStatus::EXPIRED->value, 'path' => null], ['id' => array_column($rows, 'id')]);
        }

        return count($rows);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private static function serializableFilters(array $filters): array
    {
        return array_map(static fn(mixed $v): mixed => $v instanceof DateTime ? ['date' => $v->format('Y-m-d')] : $v, $filters);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private static function restoreFilters(array $filters): array
    {
        return array_map(static fn(mixed $v): mixed => is_array($v) && isset($v['date']) && count($v) === 1 ? (DateTime::createFromFormat('!Y-m-d', (string)$v['date']) ?: null) : $v, $filters);
    }
}
