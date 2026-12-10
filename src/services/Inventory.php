<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\base\LocalFsInterface;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\models\Volume;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\helpers\Duplicates;
use Tahadudhiya\AssetMonitor\helpers\Size;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\UsageRecord;
use yii\base\Component;

/**
 * The asset inventory: the only code that adds and refreshes rows of `assetmonitor_assets`
 * (classification writes the usage columns, hashing the hash columns).
 *
 * Assets are read from Craft's own tables with read-only queries in ID order, a batch at a time;
 * each one's physical file is checked through Craft's filesystem API. A file is only "missing"
 * when the filesystem answered that it isn't there; a permission problem, a network error or an
 * exception is recorded as such and makes the asset uncertain, never unused.
 */
class Inventory extends Component
{
    /** Attempts at a remote file check that failed with an error (not "not found"). */
    private const PROBE_ATTEMPTS = 2;

    /** @var array<int, Volume|null> */
    private array $volumes = [];

    /**
     * IDs of the volumes Asset Monitor scans: every volume, or those chosen in the settings, less
     * the excluded ones.
     *
     * @return list<int>
     */
    public function scannedVolumeIds(): array
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $ids = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            if (($settings->volumes === [] || in_array($volume->handle, $settings->volumes, true)) && !in_array($volume->handle, $settings->excludedVolumes, true)) {
                $ids[] = (int)$volume->id;
            }
        }

        return $ids;
    }

    /**
     * Craft's assets in a scan's scope: not trashed, in a scanned volume, outside excluded
     * folders; optionally only those changed since a date.
     *
     * @param list<int>|null $volumeIds
     * @param list<int>|null $assetIds
     */
    public function assetQuery(?array $volumeIds = null, ?array $assetIds = null, ?string $changedSince = null): Query
    {
        $volumes = $this->scannedVolumeIds();

        if ($volumeIds !== null) {
            $volumes = array_values(array_intersect($volumes, $volumeIds));
        }

        $query = (new Query())
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->leftJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
            ->where(['elements.dateDeleted' => null, 'assets.volumeId' => $volumes ?: [0]]);

        if ($assetIds !== null) {
            $query->andWhere(['assets.id' => $assetIds ?: [0]]);
        }

        if ($changedSince !== null) {
            $query->andWhere(['or', ['>=', 'elements.dateUpdated', $changedSince], ['>=', 'assets.dateModified', $changedSince]]);
        }

        foreach ($this->excludedFolders() as [$volumeId, $path]) {
            $query->andWhere(['not', ['and', ['assets.volumeId' => $volumeId], ['like', 'folders.path', $path . '%', false]]]);
        }

        return $query;
    }

    /**
     * @return list<array{0: int, 1: string}> Volume ID and folder path prefix.
     */
    private function excludedFolders(): array
    {
        $result = [];

        foreach (AssetMonitor::getInstance()->getSettings()->excludedFolders as $entry) {
            [$handle, $path] = array_pad(explode(':', $entry, 2), 2, '');
            $volume = Craft::$app->getVolumes()->getVolumeByHandle($handle);

            if ($volume !== null) {
                $path = trim($path, '/');
                $result[] = [(int)$volume->id, addcslashes($path === '' ? '' : $path . '/', '%_\\')];
            }
        }

        return $result;
    }

    /**
     * Reads one batch of assets after $afterId.
     *
     * @param list<int>|null $volumeIds
     * @param list<int>|null $assetIds
     * @return array{0: int|null, 1: int} The last asset ID read (null at the end) and how many.
     */
    public function scanBatch(?array $volumeIds, ?array $assetIds, int $afterId, int $limit, ?string $changedSince, ?int $scanId): array
    {
        $rows = $this->assetQuery($volumeIds, $assetIds, $changedSince)
            ->select(self::COLUMNS)
            ->andWhere(['>', 'assets.id', $afterId])
            ->orderBy(['assets.id' => SORT_ASC])
            ->limit($limit)
            ->all();

        $this->write($rows, $scanId);

        return [$rows === [] ? null : (int)end($rows)['id'], count($rows)];
    }

    /**
     * Reads some assets again now (after Craft saved or replaced them), and forgets those that
     * were deleted, trashed or are no longer in a scanned volume.
     *
     * @param list<int> $assetIds
     */
    public function refresh(array $assetIds): void
    {
        foreach (array_chunk($assetIds, 200) as $chunk) {
            $rows = $this->assetQuery(null, $chunk)->select(self::COLUMNS)->all();
            $this->write($rows, null);
            $gone = array_values(array_diff($chunk, array_map(static fn(array $row): int => (int)$row['id'], $rows)));

            if ($gone !== []) {
                $this->forget($gone);
            }
        }
    }

    /**
     * Forgets assets: their rows and their evidence. Recycle bin manifests are kept.
     *
     * @param list<int> $assetIds
     */
    public function forget(array $assetIds): void
    {
        foreach (array_chunk($assetIds, 1000) as $chunk) {
            Db::delete(UsageRecord::TABLE, ['assetId' => $chunk]);
            Db::delete(AssetRecord::TABLE, ['assetId' => $chunk]);
        }
    }

    /**
     * After a scan that read every asset in its scope (`fileCheckedAt` is when the inventory read
     * it; `dateScanned` is when usage detection last completed for it): forgets rows of assets that are gone,
     * trashed, or no longer in scope (an excluded volume or folder).
     *
     * @param list<int>|null $volumeIds
     */
    public function pruneNotScannedSince(string $since, ?array $volumeIds): int
    {
        $condition = ['and', ['or', ['<', 'fileCheckedAt', $since], ['fileCheckedAt' => null]]];

        if ($volumeIds !== null) {
            $condition[] = ['volumeId' => $volumeIds];
        }

        $ids = array_map('intval', (new Query())->select(['assetId'])->from(AssetRecord::TABLE)->where($condition)->column());
        $this->forget($ids);

        // Rows of volumes no longer scanned at all.
        $scanned = $this->scannedVolumeIds();
        $orphans = array_map('intval', (new Query())->select(['assetId'])->from(AssetRecord::TABLE)->where(['not', ['volumeId' => $scanned ?: [0]]])->column());
        $this->forget($orphans);

        return count($ids) + count($orphans);
    }

    /**
     * Forgets assets that were trashed (the recycle bin trashes them; Craft's own Delete does too).
     */
    public function pruneTrashed(): int
    {
        $ids = array_map('intval', (new Query())
            ->select(['am.assetId'])
            ->from(['am' => AssetRecord::TABLE])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[am.assetId]]')
            ->where(['not', ['elements.dateDeleted' => null]])
            ->column());
        $this->forget($ids);

        return count($ids);
    }

    private const COLUMNS = [
        'assets.id', 'assets.volumeId', 'assets.folderId', 'assets.filename', 'assets.kind', 'assets.size',
        'assets.dateModified', 'elements.dateUpdated', 'elements.dateCreated', 'folderPath' => 'folders.path',
    ];

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function write(array $rows, ?int $scanId): void
    {
        if ($rows === []) {
            return;
        }

        $plugin = AssetMonitor::getInstance();
        $settings = $plugin->getSettings();
        $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
        $existing = (new Query())
            ->select(['assetId', 'contentHash', 'hashSize', 'hashDateModified', 'usageStatus'])
            ->from(AssetRecord::TABLE)
            ->where(['assetId' => $ids])
            ->indexBy('assetId')
            ->all();
        $now = Db::prepareDateForDb(new DateTime());
        $unexpected = array_flip($settings->unexpectedExtensions);

        foreach ($rows as $row) {
            $assetId = (int)$row['id'];
            $volume = $this->volume((int)$row['volumeId']);
            $path = ($row['folderPath'] ?? '') . $row['filename'];
            $extension = strtolower(pathinfo((string)$row['filename'], PATHINFO_EXTENSION));
            $size = $row['size'] !== null ? (int)$row['size'] : null;
            [$fileStatus, $fileError, $actualSize] = $volume !== null ? $this->probe($volume, $path) : [FileStatus::REMOTE_ERROR, 'The volume could not be loaded.', null];

            if ($actualSize !== null && $size !== $actualSize) {
                // The file changed outside Craft: its record is out of date.
                $size = $actualSize;
            }

            $dateModified = $row['dateModified'] !== null ? DateTimeHelper::toDateTime($row['dateModified']) : null;
            $previous = $existing[$assetId] ?? null;
            $hashValid = $previous !== null && Duplicates::hashValid(
                $previous['contentHash'],
                $previous['hashSize'] !== null ? (int)$previous['hashSize'] : null,
                $previous['hashDateModified'] !== null && ($hashDate = DateTimeHelper::toDateTime($previous['hashDateModified'])) ? $hashDate->getTimestamp() : null,
                $size,
                $dateModified?->getTimestamp(),
            );
            $group = Size::group((string)$row['kind']);
            $threshold = $settings->oversizedThresholdFor($group, $volume?->handle);

            $columns = [
                'volumeId' => (int)$row['volumeId'],
                'folderId' => $row['folderId'] !== null ? (int)$row['folderId'] : null,
                'extension' => mb_substr($extension, 0, 32),
                'kind' => mb_substr((string)$row['kind'], 0, 50),
                'size' => $size,
                'fileStatus' => $fileStatus->value,
                'fileError' => $fileError !== null ? mb_substr($fileError, 0, 255) : null,
                'fileCheckedAt' => $now,
                'isOversized' => $size !== null && $size > $threshold,
                'isEmpty' => $fileStatus === FileStatus::OK && $size === 0,
                'unexpectedExtension' => isset($unexpected[$extension]),
                'scanFailed' => $fileStatus->isInconclusive(),
            ];

            // Only a scan takes the snapshot cleanup compares with: a later save makes the result stale.
            if ($scanId !== null) {
                $columns += ['scanId' => $scanId, 'assetDateModified' => $row['dateModified'], 'assetDateUpdated' => $row['dateUpdated']];
            }

            if (!$hashValid) {
                $columns += ['contentHash' => null, 'hashSize' => null, 'hashDateModified' => null, 'hashedAt' => null, 'hashError' => null, 'isDuplicate' => false];
            }

            if ($previous === null) {
                $columns['usageStatus'] = UsageStatus::NOT_SCANNED->value;
            }

            Db::upsert(AssetRecord::TABLE, ['assetId' => $assetId] + $columns, $columns);
        }
    }

    /**
     * Checks a file through the volume's filesystem.
     *
     * @return array{0: FileStatus, 1: string|null, 2: int|null} Status, what went wrong, and the
     *     file's size when it could be read cheaply (local files).
     */
    public function probe(Volume $volume, string $path): array
    {
        try {
            $fs = $volume->getFs();
        } catch (\Throwable $exception) {
            return [FileStatus::REMOTE_ERROR, self::safeMessage($exception), null];
        }

        if ($fs instanceof LocalFsInterface) {
            $full = rtrim($fs->getRootPath(), '/\\') . DIRECTORY_SEPARATOR . $volume->getSubpath() . $path;

            clearstatcache(true, $full);

            if (!file_exists($full)) {
                // A directory that can't be read looks the same as a missing file.
                $directory = dirname($full);

                return is_dir($directory) && !is_readable($directory)
                    ? [FileStatus::PERMISSION, 'The folder can’t be read.', null]
                    : [FileStatus::MISSING, null, null];
            }

            if (!is_readable($full)) {
                return [FileStatus::PERMISSION, 'The file can’t be read.', null];
            }

            $size = @filesize($full);

            return [FileStatus::OK, null, $size === false ? null : $size];
        }

        $delay = AssetMonitor::getInstance()->getSettings()->remoteRequestDelay;
        $last = null;

        for ($attempt = 1; $attempt <= self::PROBE_ATTEMPTS; $attempt++) {
            if ($delay > 0) {
                usleep($delay * 1000);
            }

            try {
                return $volume->fileExists($path) ? [FileStatus::OK, null, null] : [FileStatus::MISSING, null, null];
            } catch (\Throwable $exception) {
                $last = $exception;
            }
        }

        return [self::classifyError($last), self::safeMessage($last), null];
    }

    /**
     * Sorts a filesystem error into permission, temporary network trouble, or another storage error.
     */
    public static function classifyError(?\Throwable $exception): FileStatus
    {
        if ($exception === null) {
            return FileStatus::UNKNOWN;
        }

        $message = strtolower($exception->getMessage() . ' ' . ($exception->getPrevious()?->getMessage() ?? ''));

        return match (true) {
            str_contains($message, '403') || str_contains($message, 'access denied') || str_contains($message, 'forbidden') || str_contains($message, 'permission') || str_contains($message, 'unauthorized') => FileStatus::PERMISSION,
            str_contains($message, 'timed out') || str_contains($message, 'timeout') || str_contains($message, 'could not resolve') || str_contains($message, 'connection') || str_contains($message, '503') || str_contains($message, 'throttl') || str_contains($message, 'slow down') => FileStatus::TEMPORARY,
            default => FileStatus::REMOTE_ERROR,
        };
    }

    /** An error message with any URL query string (signatures) and credentials removed. */
    public static function safeMessage(?\Throwable $exception): string
    {
        $message = $exception?->getMessage() ?? 'Unknown error';
        $message = (string)preg_replace('#(https?://)[^/@\s]+@#i', '$1', $message);
        $message = (string)preg_replace('#(https?://[^\s?"\']+)\?[^\s"\']*#i', '$1', $message);

        return mb_substr($message, 0, 250);
    }

    public function volume(int $id): ?Volume
    {
        if (!array_key_exists($id, $this->volumes)) {
            $this->volumes[$id] = Craft::$app->getVolumes()->getVolumeById($id);
        }

        return $this->volumes[$id];
    }

    public function isLocal(Volume $volume): bool
    {
        try {
            return $volume->getFs() instanceof LocalFsInterface;
        } catch (\Throwable) {
            return false;
        }
    }
}
