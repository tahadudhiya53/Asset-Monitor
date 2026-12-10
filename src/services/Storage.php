<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\RecycleStatus;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\events\StorageReportEvent;
use Tahadudhiya\AssetMonitor\helpers\Size;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\RecycleBinRecord;
use Tahadudhiya\AssetMonitor\records\SnapshotRecord;
use yii\base\Component;

/**
 * Storage analytics, from Craft's own asset sizes and Asset Monitor's classification.
 *
 * Nothing is counted twice: totals by usage status partition the library (every asset has exactly
 * one status), while duplicate, protected and oversized storage are overlapping views shown apart
 * and never added to them. Potential savings count only potentially unused assets that are not
 * protected; duplicate savings are shown separately. Reclaimed storage counts only what the
 * recycle bin actually removed, less the backups still kept.
 */
class Storage extends Component
{
    /** @event StorageReportEvent Add rows to the storage report. */
    public const EVENT_DEFINE_REPORT = 'defineReport';

    /**
     * Assets the user may see, joined with what Asset Monitor knows of them.
     */
    public function baseQuery(?User $user): Query
    {
        return (new Query())
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->leftJoin(['am' => AssetRecord::TABLE], '[[am.assetId]] = [[assets.id]]')
            ->where(['elements.dateDeleted' => null])
            ->andWhere(AssetMonitor::getInstance()->getAccess()->condition($user));
    }

    /**
     * The headline numbers: counts and bytes by usage status, the overlapping views, savings, the
     * recycle bin and reclaimed storage.
     *
     * @return array<string, mixed>
     */
    public function totals(?User $user): array
    {
        $byStatus = $this->baseQuery($user)
            ->select(['status' => 'COALESCE([[am.usageStatus]], :notScanned)', 'n' => 'COUNT(*)', 'bytes' => 'SUM([[assets.size]])'])
            ->addParams([':notScanned' => UsageStatus::NOT_SCANNED->value])
            ->groupBy(['status'])
            ->all();
        $counts = array_fill_keys(array_map(static fn(UsageStatus $s): string => $s->value, UsageStatus::cases()), 0);
        $bytes = $counts;

        foreach ($byStatus as $row) {
            $counts[(string)$row['status']] = (int)$row['n'];
            $bytes[(string)$row['status']] = (int)$row['bytes'];
        }

        $flag = fn(array $condition): array => $this->baseQuery($user)->select(['n' => 'COUNT(*)', 'bytes' => 'SUM([[assets.size]])'])->andWhere($condition)->one() ?: ['n' => 0, 'bytes' => 0];
        $duplicates = $flag(['am.isDuplicate' => true]);
        $protected = $flag(['am.isProtected' => true]);
        $oversized = $flag(['am.isOversized' => true]);
        $missing = $this->baseQuery($user)->select(['n' => 'COUNT(*)'])->andWhere(['am.fileStatus' => 'missing'])->scalar();
        $inaccessible = $this->baseQuery($user)->select(['n' => 'COUNT(*)'])->andWhere(['am.fileStatus' => ['permission', 'remote-error', 'temporary', 'unknown']])->scalar();
        $stale = $this->baseQuery($user)->select(['n' => 'COUNT(*)'])->andWhere(['am.stale' => true])->scalar();
        $minAge = AssetMonitor::getInstance()->getSettings()->minAssetAgeDays;
        $recent = $this->baseQuery($user)->select(['n' => 'COUNT(*)'])->andWhere(['>', 'elements.dateCreated', Db::prepareDateForDb((new DateTime())->modify("-$minAge days"))])->scalar();
        $potential = (int)$this->baseQuery($user)
            ->andWhere(['am.usageStatus' => UsageStatus::UNUSED->value, 'am.isProtected' => false])
            ->sum('[[assets.size]]');
        $recycle = $this->recycleBinTotals();

        return [
            'assets' => array_sum($counts),
            'bytes' => array_sum($bytes),
            'counts' => $counts,
            'statusBytes' => $bytes,
            'duplicates' => ['count' => (int)$duplicates['n'], 'bytes' => (int)$duplicates['bytes'], 'savings' => AssetMonitor::getInstance()->getHashes()->totalSavings($user)],
            'protected' => ['count' => (int)$protected['n'], 'bytes' => (int)$protected['bytes']],
            'oversized' => ['count' => (int)$oversized['n'], 'bytes' => (int)$oversized['bytes']],
            'missing' => (int)$missing,
            'inaccessible' => (int)$inaccessible,
            'stale' => (int)$stale,
            'recent' => (int)$recent,
            'potentialSavings' => $potential,
            'recycleBin' => $recycle,
            'volumes' => count(AssetMonitor::getInstance()->getAccess()->viewableVolumeIds($user)),
        ];
    }

    /**
     * What the recycle bin holds and has removed. "Removed" is original storage no longer in the
     * volumes; "backups" is what the recycle bin still keeps; "net" is the difference.
     *
     * @return array{count: int, backupBytes: int, removedBytes: int, purgedBytes: int, netBytes: int}
     */
    public function recycleBinTotals(): array
    {
        $rows = (new Query())
            ->select(['status', 'n' => 'COUNT(*)', 'bytes' => 'SUM([[size]])'])
            ->from(RecycleBinRecord::TABLE)
            ->where(['status' => [RecycleStatus::QUARANTINED->value, RecycleStatus::PURGED->value]])
            ->groupBy(['status'])
            ->indexBy('status')
            ->all();
        $held = (int)($rows[RecycleStatus::QUARANTINED->value]['bytes'] ?? 0);
        $purged = (int)($rows[RecycleStatus::PURGED->value]['bytes'] ?? 0);

        return [
            'count' => (int)($rows[RecycleStatus::QUARANTINED->value]['n'] ?? 0),
            'backupBytes' => $held,
            'removedBytes' => $held + $purged,
            'purgedBytes' => $purged,
            'netBytes' => $purged,
        ];
    }

    /**
     * Storage grouped by a dimension: volume, kind, extension or folder (top folders only).
     *
     * @return list<array{label: string, count: int, bytes: int, key: string}>
     */
    public function breakdown(string $by, ?User $user, int $limit = 50): array
    {
        $query = $this->baseQuery($user)->select(['n' => 'COUNT(*)', 'bytes' => 'SUM([[assets.size]])']);

        switch ($by) {
            case 'volume':
                $query->addSelect(['key' => 'assets.volumeId'])->groupBy(['assets.volumeId']);
                break;
            case 'kind':
                $query->addSelect(['key' => 'assets.kind'])->groupBy(['assets.kind']);
                break;
            case 'extension':
                $query->addSelect(['key' => 'am.extension'])->groupBy(['am.extension']);
                break;
            case 'folder':
                $query->innerJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
                    ->addSelect(['key' => 'assets.folderId', 'path' => 'MAX([[folders.path]])', 'volumeId' => 'MAX([[assets.volumeId]])'])
                    ->groupBy(['assets.folderId']);
                break;
            default:
                throw new \InvalidArgumentException("Unknown breakdown: $by");
        }

        $rows = $query->orderBy(['bytes' => SORT_DESC])->limit($limit)->all();
        $volumes = Craft::$app->getVolumes();

        return array_map(static function(array $row) use ($by, $volumes): array {
            $label = match ($by) {
                'volume' => $volumes->getVolumeById((int)$row['key'])->name ?? '?',
                'kind' => \craft\helpers\Assets::getFileKindLabel((string)$row['key']),
                'extension' => $row['key'] ? '.' . $row['key'] : Craft::t('asset-monitor', 'Not scanned'),
                'folder' => ($volumes->getVolumeById((int)$row['volumeId'])->name ?? '?') . ' / ' . ((string)$row['path'] ?: ''),
            };

            return ['label' => $label, 'count' => (int)$row['n'], 'bytes' => (int)$row['bytes'], 'key' => (string)$row['key']];
        }, $rows);
    }

    /**
     * The largest assets, with their usage.
     *
     * @return list<array<string, mixed>>
     */
    public function largest(?User $user, int $limit = 25): array
    {
        return $this->baseQuery($user)
            ->select(['assets.id', 'assets.filename', 'assets.size', 'assets.kind', 'assets.volumeId', 'am.usageStatus', 'am.liveUsageCount', 'am.isOversized'])
            ->orderBy(['assets.size' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /**
     * Records today's totals over the whole library (one row per day; a later one replaces it).
     *
     * @return int The snapshot's ID.
     */
    public function takeSnapshot(?int $transformBytes = null): int
    {
        $totals = $this->totals(null);
        $byVolume = [];

        foreach ($this->breakdown('volume', null, 500) as $row) {
            $byVolume[$row['key']] = ['bytes' => $row['bytes'], 'count' => $row['count']];
        }

        $byKind = [];

        foreach ($this->breakdown('kind', null, 100) as $row) {
            $byKind[$row['key']] = ['bytes' => $row['bytes'], 'count' => $row['count']];
        }

        $date = (new DateTime())->format('Y-m-d');
        $columns = [
            'assetCount' => $totals['assets'],
            'totalBytes' => $totals['bytes'],
            'usedBytes' => $totals['statusBytes'][UsageStatus::USED->value] ?? 0,
            'unusedBytes' => $totals['statusBytes'][UsageStatus::UNUSED->value] ?? 0,
            'uncertainBytes' => $totals['statusBytes'][UsageStatus::UNCERTAIN->value] ?? 0,
            'duplicateBytes' => $totals['duplicates']['savings'],
            'protectedBytes' => $totals['protected']['bytes'],
            'oversizedBytes' => $totals['oversized']['bytes'],
            'recycleBinBytes' => $totals['recycleBin']['backupBytes'],
            'reclaimedBytes' => $totals['recycleBin']['removedBytes'],
            'unindexedBytes' => AssetMonitor::getInstance()->getIssues()->unindexedBytes(null),
            'transformBytes' => $transformBytes,
            'byVolume' => Json::encode($byVolume),
            'byKind' => Json::encode($byKind),
        ];

        Db::upsert(SnapshotRecord::TABLE, ['dateTaken' => $date] + $columns, $columns);
        AssetMonitor::getInstance()->getAuditLog()->log('snapshot', 'success', Craft::t('asset-monitor', 'Storage snapshot taken: {size} in {count, number} assets.', ['size' => Size::format($totals['bytes']), 'count' => $totals['assets']]), ['bytes' => $totals['bytes']]);

        return (int)(new Query())->select(['id'])->from(SnapshotRecord::TABLE)->where(['dateTaken' => $date])->scalar();
    }

    /**
     * Snapshots, oldest first, for growth charts.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $days = 365): array
    {
        $since = (new DateTime())->modify("-$days days")->format('Y-m-d');

        return (new Query())
            ->from(SnapshotRecord::TABLE)
            ->where(['>=', 'dateTaken', $since])
            ->orderBy(['dateTaken' => SORT_ASC])
            ->limit(1000)
            ->all();
    }

    /**
     * Rows other code adds to the report.
     *
     * @param array<string, mixed> $report
     * @return list<array{label: string, bytes: int|null, note?: string}>
     */
    public function extraRows(array $report): array
    {
        if (!$this->hasEventHandlers(self::EVENT_DEFINE_REPORT)) {
            return [];
        }

        $event = new StorageReportEvent(['report' => $report]);
        $this->trigger(self::EVENT_DEFINE_REPORT, $event);

        return $event->extra;
    }

    /**
     * Whether total original storage is over the configured warning threshold.
     */
    public function overThreshold(?int $bytes = null): bool
    {
        $mb = AssetMonitor::getInstance()->getSettings()->storageWarningMb;

        return $mb !== null && ($bytes ?? $this->totals(null)['bytes']) > $mb * 1024 * 1024;
    }
}
