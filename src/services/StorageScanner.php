<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\models\FsListing;
use craft\models\Volume;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\IssueStatus;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\records\IssueRecord;
use yii\base\Component;

/**
 * Lists each scanned volume's storage to find files that have no asset (unindexed files), and
 * measures image transforms apart from originals.
 *
 * Folders are listed one at a time, never recursively in one call, with the folders still to list
 * kept in the scan's cursor, so a volume of any size is listed across many queue jobs. Transform
 * folders (`_name`), hidden files, system files and temporary files are never reported. A volume
 * whose storage can't be listed is reported as a storage error and the scan carries on.
 */
class StorageScanner extends Component
{
    /** Folders listed per job, at most. */
    private const FOLDERS_PER_BATCH = 25;

    /** Entries read per job before stopping at the end of a folder. */
    private const ENTRIES_PER_BATCH = 5000;

    /** File names never reported as unindexed. */
    private const IGNORED_FILES = ['/^\./', '/^thumbs\.db$/i', '/^desktop\.ini$/i', '/~$/', '/\.(tmp|temp|part|crdownload|swp|bak)$/i', '/^icon\r$/'];

    /** Folder names never entered. */
    private const IGNORED_FOLDERS = ['/^\./', '/^__macosx$/i', '/^(backups?|tmp|temp)$/i', '/^@eadir$/i'];

    /**
     * Lists the next folders. The cursor starts null and is null again once every volume is done.
     *
     * @param list<int> $volumeIds
     * @param array<string, mixed>|null $cursor
     * @return array{cursor: array<string, mixed>|null, processed: int, warnings: list<string>, transformBytes: int, unindexed: int}
     */
    public function batch(array $volumeIds, ?array $cursor, ?int $scanId): array
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $cursor ??= ['volume' => 0, 'dirs' => null];
        $warnings = [];
        $processed = 0;
        $transformBytes = 0;
        $unindexed = 0;
        $folders = 0;

        while ($folders < self::FOLDERS_PER_BATCH && $processed < self::ENTRIES_PER_BATCH) {
            $volumeId = $volumeIds[$cursor['volume']] ?? null;

            if ($volumeId === null) {
                return ['cursor' => null, 'processed' => $processed, 'warnings' => $warnings, 'transformBytes' => $transformBytes, 'unindexed' => $unindexed];
            }

            $volume = AssetMonitor::getInstance()->getInventory()->volume($volumeId);

            if ($volume === null) {
                $cursor = ['volume' => $cursor['volume'] + 1, 'dirs' => null];
                continue;
            }

            if ($cursor['dirs'] === null) {
                if (!$settings->listRemoteFilesystems && !AssetMonitor::getInstance()->getInventory()->isLocal($volume)) {
                    $warnings[] = Craft::t('asset-monitor', 'The storage of {volume} was not listed: listing remote storage is turned off.', ['volume' => $volume->name]);
                    $cursor = ['volume' => $cursor['volume'] + 1, 'dirs' => null];
                    continue;
                }

                $cursor['dirs'] = [['', false]];
            }

            if ($cursor['dirs'] === []) {
                $cursor = ['volume' => $cursor['volume'] + 1, 'dirs' => null];
                continue;
            }

            [$dir, $inTransform] = array_pop($cursor['dirs']);
            $folders++;

            try {
                [$files, $subdirs] = $this->listFolder($volume, $dir);
            } catch (\Throwable $exception) {
                $message = Inventory::safeMessage($exception);
                $warnings[] = Craft::t('asset-monitor', 'The folder “{folder}” of {volume} could not be listed: {error}', ['folder' => $dir === '' ? '/' : $dir, 'volume' => $volume->name, 'error' => $message]);
                $this->recordIssue(IssueType::STORAGE_ERROR, $volumeId, $dir, null, null, mb_substr($message, 0, 255), $scanId);
                continue;
            }

            foreach ($subdirs as $subdir) {
                $name = basename($subdir);

                if (self::ignored($name, self::IGNORED_FOLDERS)) {
                    continue;
                }

                $cursor['dirs'][] = [$subdir, $inTransform || str_starts_with($name, '_')];
            }

            $processed += count($files) + count($subdirs);

            if ($inTransform) {
                if ($settings->reportTransforms) {
                    $transformBytes += array_sum(array_map(static fn(FsListing $file): int => (int)$file->getFileSize(), $files));
                }

                continue;
            }

            $unindexed += $this->compare($volume, $dir, $files, $scanId);
        }

        return ['cursor' => $cursor, 'processed' => $processed, 'warnings' => $warnings, 'transformBytes' => $transformBytes, 'unindexed' => $unindexed];
    }

    /**
     * A folder's files and subfolders, with paths relative to the volume.
     *
     * @return array{0: list<FsListing>, 1: list<string>}
     */
    private function listFolder(Volume $volume, string $dir): array
    {
        $subpath = $volume->getSubpath();
        $files = [];
        $dirs = [];

        foreach ($volume->getFileList($dir, false) as $listing) {
            $uri = $listing->getUri();

            if ($subpath !== '' && str_starts_with($uri, $subpath)) {
                $uri = substr($uri, strlen($subpath));
            }

            $uri = ltrim($uri, '/');

            if ($listing->getIsDir()) {
                $dirs[] = rtrim($uri, '/') . '/';
            } elseif (!self::ignored($listing->getBasename(), self::IGNORED_FILES)) {
                $files[] = $listing;
            }
        }

        return [$files, $dirs];
    }

    /**
     * Records the files of one folder that have no asset.
     *
     * @param list<FsListing> $files
     */
    private function compare(Volume $volume, string $dir, array $files, ?int $scanId): int
    {
        if ($files === []) {
            return 0;
        }

        $indexed = [];

        foreach (array_chunk($files, 500) as $chunk) {
            $names = array_map(static fn(FsListing $file): string => $file->getBasename(), $chunk);
            $rows = (new Query())
                ->select(['assets.filename'])
                ->from(['assets' => Table::ASSETS])
                ->innerJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
                ->where(['assets.volumeId' => $volume->id, 'assets.filename' => $names])
                ->andWhere(['folders.path' => $dir === '' ? [null, ''] : $dir])
                ->column();

            foreach ($rows as $name) {
                $indexed[strtolower((string)$name)] = true;
            }
        }

        $count = 0;

        foreach ($files as $file) {
            if (isset($indexed[strtolower($file->getBasename())])) {
                continue;
            }

            $date = $file->getDateModified();
            $this->recordIssue(IssueType::UNINDEXED, (int)$volume->id, $dir . $file->getBasename(), $file->getFileSize(), $date !== null ? (new DateTime())->setTimestamp($date) : null, null, $scanId);
            $count++;
        }

        return $count;
    }

    private function recordIssue(IssueType $type, ?int $volumeId, string $path, ?int $size, ?DateTime $date, ?string $detail, ?int $scanId): void
    {
        Db::upsert(IssueRecord::TABLE, [
            'issueKey' => sha1($type->value . ':' . $volumeId . ':' . $path),
            'type' => $type->value,
            'volumeId' => $volumeId,
            'path' => $path,
            'size' => $size,
            'fileDateModified' => $date !== null ? Db::prepareDateForDb($date) : null,
            'detail' => $detail,
            'status' => IssueStatus::OPEN->value,
            'scanId' => $scanId,
        ], [
            'size' => $size,
            'fileDateModified' => $date !== null ? Db::prepareDateForDb($date) : null,
            'detail' => $detail,
            'scanId' => $scanId,
        ]);
    }

    /**
     * After every volume was listed: forgets unindexed files and storage errors not seen again.
     * Files someone chose to keep stay kept while they exist.
     *
     * @param list<int> $volumeIds
     */
    public function pruneNotSeenSince(string $since, array $volumeIds): int
    {
        return Db::delete(IssueRecord::TABLE, [
            'and',
            ['type' => [IssueType::UNINDEXED->value, IssueType::STORAGE_ERROR->value]],
            ['volumeId' => $volumeIds ?: [0]],
            ['<', 'dateUpdated', $since],
            ['not', ['status' => IssueStatus::REMOVED->value]],
        ]);
    }

    /**
     * @param list<string> $patterns
     */
    private static function ignored(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
