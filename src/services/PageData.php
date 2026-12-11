<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExternalUse;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\enums\ProtectionType;
use Tahadudhiya\AssetMonitor\enums\RecycleStatus;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\records\RecycleBinRecord;
use yii\base\Component;

/**
 * The one place each page's data is put together. Controllers check access and parse input, then
 * hand over to these builders; templates only display what they get. Every builder applies the
 * user's asset permissions through the services it reads.
 */
class PageData extends Component
{
    /** Assets views that are the asset list narrowed by usage status (the rest are their own views). */
    public const STATUS_VIEWS = [
        'all' => [],
        'used' => [UsageStatus::USED],
        'review' => [UsageStatus::DRAFT_ONLY, UsageStatus::REVISION_ONLY],
        'uncertain' => [UsageStatus::UNCERTAIN],
        'not-scanned' => [UsageStatus::NOT_SCANNED],
        'protected' => [],
    ];

    /** The issue lists under Assets → Issues. */
    public const ISSUE_VIEWS = ['missing', 'inaccessible', 'oversized', 'empty', 'unexpected', 'hash-failed', 'unindexed', 'references'];

    private function plugin(): AssetMonitor
    {
        return AssetMonitor::getInstance();
    }

    /**
     * Overview: totals, the scan in progress or last finished, storage and growth.
     *
     * @return array<string, mixed>
     */
    public function overview(User $user, bool $withStorage): array
    {
        $plugin = $this->plugin();
        $scans = $plugin->getScans();
        $storage = $plugin->getStorage();

        $data = [
            'totals' => $storage->totals($user),
            'issueCounts' => $plugin->getIssues()->counts($user),
            'activeScan' => $scans->active(),
            'latestScan' => $scans->latest(),
            'lastFull' => $scans->latestCompleted([ScanType::FULL]),
            'lastScan' => $scans->latestCompleted([ScanType::FULL, ScanType::INCREMENTAL, ScanType::VOLUME, ScanType::ASSETS]),
            'disabledDetectors' => $plugin->getDetection()->disabledRequired(),
            'pendingChanges' => $plugin->getDetection()->pendingChanges(),
            'overThreshold' => $storage->overThreshold(),
            'withStorage' => $withStorage,
            'settings' => $plugin->getSettings(),
        ];

        if ($withStorage) {
            $history = $storage->history(365);
            $latest = $history === [] ? null : end($history);
            $data += [
                'history' => $history,
                'byKind' => $storage->breakdown('kind', $user, 12),
                'byVolume' => $storage->breakdown('volume', $user, 12),
                'byExtension' => $storage->breakdown('extension', $user, 20),
                'byFolder' => $storage->breakdown('folder', $user, 20),
                'largest' => $plugin->getAssetList()->withAssets($storage->largest($user, 10)),
                'transformBytes' => $latest['transformBytes'] ?? null,
                'unindexedBytes' => $plugin->getIssues()->unindexedBytes($user),
                'reclaimedHistory' => $this->reclaimedHistory(),
                'extra' => $storage->extraRows([]),
            ];
        }

        return $data;
    }

    /**
     * How many assets each Assets view holds, for the tab labels.
     *
     * @return array<string, int>
     */
    public function viewCounts(User $user): array
    {
        $plugin = $this->plugin();
        $totals = $plugin->getStorage()->totals($user);
        $issues = $plugin->getIssues()->counts($user);

        return [
            'all' => $totals['assets'],
            'used' => $totals['counts'][UsageStatus::USED->value] ?? 0,
            'review' => ($totals['counts'][UsageStatus::DRAFT_ONLY->value] ?? 0) + ($totals['counts'][UsageStatus::REVISION_ONLY->value] ?? 0),
            'uncertain' => $totals['counts'][UsageStatus::UNCERTAIN->value] ?? 0,
            'not-scanned' => $totals['counts'][UsageStatus::NOT_SCANNED->value] ?? 0,
            'duplicates' => $totals['duplicates']['count'],
            'issues' => $totals['missing'] + $totals['inaccessible'] + $totals['oversized']['count'] + ($issues[IssueType::UNINDEXED->value] ?? 0),
            'protected' => $totals['protected']['count'],
            'unused' => $totals['counts'][UsageStatus::UNUSED->value] ?? 0,
        ];
    }

    /**
     * Duplicate groups the user may see, largest savings first.
     *
     * @return array<string, mixed>
     */
    public function duplicates(User $user, ?int $volumeId, int $page, int $pageSize): array
    {
        $hashes = $this->plugin()->getHashes();
        $query = $hashes->groupsQuery($user, $volumeId);
        $total = (int)(new Query())->from(['g' => $query])->count();
        $groups = [];

        foreach ((clone $query)->orderBy(['savings' => SORT_DESC, 'am.contentHash' => SORT_ASC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all() as $row) {
            $groups[] = $row + $hashes->group((string)$row['contentHash'], $user);
        }

        return [
            'groups' => $groups,
            'pageInfo' => self::pageInfo($total, $page, $pageSize),
            'totalSavings' => $hashes->totalSavings($user),
            'hashingOn' => $this->plugin()->getSettings()->hashDuplicates,
        ];
    }

    /**
     * One issue list: asset-level problems as an asset list, or unindexed files, or references.
     *
     * @param array<string, mixed> $criteria
     * @return array<string, mixed>
     */
    public function issues(string $issue, User $user, array $criteria, int $page, int $pageSize): array
    {
        $plugin = $this->plugin();
        $counts = $this->issueCounts($user);
        $data = ['issue' => $issue, 'issueCounts' => $counts, 'thresholds' => $plugin->getSettings()->oversizedThresholds];

        if ($issue === 'unindexed') {
            $query = $plugin->getIssues()->query(IssueType::UNINDEXED, $user);
            $total = (int)(clone $query)->count();

            return $data + [
                'files' => $query->orderBy(['issues.size' => SORT_DESC, 'issues.id' => SORT_ASC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all(),
                'pageInfo' => self::pageInfo($total, $page, $pageSize),
                'storageErrors' => $plugin->getIssues()->query(IssueType::STORAGE_ERROR, $user)->limit(50)->all(),
            ];
        }

        if ($issue === 'references') {
            return $data + ['references' => $plugin->getIssues()->query(IssueType::UNRESOLVED_REFERENCE, $user)->orderBy(['issues.dateUpdated' => SORT_DESC])->limit(500)->all()];
        }

        return $data + ['page' => $plugin->getAssetList()->page(['health' => $issue] + $criteria, $user, $pageSize)];
    }

    /**
     * @return array<string, int>
     */
    public function issueCounts(User $user): array
    {
        $plugin = $this->plugin();
        $counts = [];

        foreach (self::ISSUE_VIEWS as $issue) {
            $counts[$issue] = match ($issue) {
                'unindexed' => (int)$plugin->getIssues()->query(IssueType::UNINDEXED, $user)->count(),
                'references' => (int)$plugin->getIssues()->query(IssueType::UNRESOLVED_REFERENCE, $user)->count(),
                default => (int)$plugin->getAssetList()->query(['health' => $issue], $user)->count('[[assets.id]]'),
            };
        }

        return $counts;
    }

    /**
     * Cleanup → Potentially unused: the list, what it could save, and the limits that apply.
     *
     * @param array<string, mixed> $criteria
     * @return array<string, mixed>
     */
    public function unused(User $user, array $criteria): array
    {
        $plugin = $this->plugin();

        return [
            'page' => $plugin->getAssetList()->page(['usage' => UsageStatus::UNUSED->value] + $criteria, $user),
            'totals' => $plugin->getStorage()->totals($user),
            'lastFull' => $plugin->getScans()->latestCompleted([ScanType::FULL]),
            'disabledDetectors' => $plugin->getDetection()->disabledRequired(),
            'frontendOff' => !$plugin->getSettings()->frontendScanEnabled,
        ];
    }

    /**
     * Cleanup → Recycle bin.
     *
     * @param array{status?: string|null, volumeId?: int|null, search?: string|null} $filters
     * @return array<string, mixed>
     */
    public function recycleBin(User $user, array $filters, int $page, int $pageSize): array
    {
        $query = $this->plugin()->getRecycleBin()->listQuery($user, $filters);
        $total = (int)(clone $query)->count();

        return [
            'items' => $query->orderBy(['bin.id' => SORT_DESC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all(),
            'pageInfo' => self::pageInfo($total, $page, $pageSize),
            'filters' => $filters,
            'statuses' => RecycleStatus::cases(),
            'binTotals' => $this->plugin()->getStorage()->recycleBinTotals(),
            'softDeleteDays' => (int)floor((int)Craft::$app->getConfig()->getGeneral()->softDeleteDuration / 86400),
        ];
    }

    /**
     * Settings → Protection rules.
     *
     * @return array<string, mixed>
     */
    public function protectionRules(User $user, ?string $type, int $page, int $pageSize): array
    {
        $plugin = $this->plugin();
        $query = $plugin->getProtection()->listQuery($user)->select(['rules.*', 'assets.filename'])->andFilterWhere(['rules.type' => $type]);
        $total = (int)(clone $query)->count();
        $rules = $query->orderBy(['rules.id' => SORT_DESC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all();
        $users = (new Query())->select(['id', 'username', 'fullName'])->from(Table::USERS)->where(['id' => array_filter(array_column($rules, 'createdById'))])->indexBy('id')->all();

        foreach ($rules as &$rule) {
            $rule['label'] = $plugin->getProtection()->describe($rule);
            $creator = $users[$rule['createdById']] ?? null;
            $rule['createdBy'] = $creator ? ($creator['fullName'] ?: $creator['username']) : null;
            $rule['expired'] = $rule['expiresAt'] !== null && strtotime($rule['expiresAt'] . ' UTC') <= time();
        }

        return [
            'rules' => $rules,
            'pageInfo' => self::pageInfo($total, $page, $pageSize),
            'type' => $type,
            'types' => ProtectionType::cases(),
            'categories' => ExternalUse::cases(),
            'minAge' => $plugin->getSettings()->minAssetAgeDays,
        ];
    }

    /**
     * Original storage removed by the recycle bin, per month (last 12).
     *
     * @return list<array{label: string, count: string, bytes: int}>
     */
    private function reclaimedHistory(): array
    {
        $rows = (new Query())
            ->select(['dateDeleted', 'size'])
            ->from(RecycleBinRecord::TABLE)
            ->where(['status' => [RecycleStatus::QUARANTINED->value, RecycleStatus::PURGED->value]])
            ->andWhere(['not', ['dateDeleted' => null]])
            ->andWhere(['>=', 'dateDeleted', \craft\helpers\Db::prepareDateForDb((new \DateTime())->modify('-12 months'))])
            ->all();
        $months = [];

        foreach ($rows as $row) {
            $month = substr((string)$row['dateDeleted'], 0, 7);
            $months[$month] = ($months[$month] ?? 0) + (int)$row['size'];
        }

        ksort($months);

        return array_map(static fn(string $month, int $bytes): array => ['label' => $month, 'count' => '', 'bytes' => $bytes], array_keys($months), array_values($months));
    }

    /**
     * @return array{total: int, page: int, pageSize: int, pageCount: int}
     */
    public static function pageInfo(int $total, int $page, int $pageSize): array
    {
        return ['total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'pageCount' => max(1, (int)ceil($total / max(1, $pageSize)))];
    }
}
