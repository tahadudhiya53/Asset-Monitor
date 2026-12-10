<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\IssueStatus;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\records\IssueRecord;
use yii\base\Component;

/**
 * Problems that belong to a file or a reference rather than an asset: unindexed files, unresolved
 * references and storage errors. Asset-level problems (missing files, oversized, empty, unexpected
 * extensions, failed hashes) are flags on the asset rows, listed through {@see AssetList}.
 */
class Issues extends Component
{
    /** Unresolved references kept per scan, at most, so a broken template can't fill the table. */
    private const MAX_UNRESOLVED = 5000;

    private int $unresolvedRecorded = 0;

    /**
     * Records a reference to an asset that doesn't exist: a reference tag to a deleted asset, or a
     * URL under a volume's base URL with no asset at that path.
     */
    public function recordUnresolved(string $reference, string $location, ?int $scanId): void
    {
        if (++$this->unresolvedRecorded > self::MAX_UNRESOLVED) {
            return;
        }

        try {
            Db::upsert(IssueRecord::TABLE, [
                'issueKey' => sha1(IssueType::UNRESOLVED_REFERENCE->value . ':' . $reference . ':' . $location),
                'type' => IssueType::UNRESOLVED_REFERENCE->value,
                'path' => mb_substr($reference, 0, 2000),
                'location' => mb_substr($location, 0, 500),
                'status' => IssueStatus::OPEN->value,
                'scanId' => $scanId,
            ], ['scanId' => $scanId]);
        } catch (\Throwable $exception) {
            Craft::warning('Asset Monitor could not record an unresolved reference: ' . $exception->getMessage(), __METHOD__);
        }
    }

    public function pruneUnresolvedSince(string $since): int
    {
        return Db::delete(IssueRecord::TABLE, ['and', ['type' => IssueType::UNRESOLVED_REFERENCE->value], ['<', 'dateUpdated', $since]]);
    }

    /**
     * Issues of a type the user may see: those in volumes they can view, and references.
     */
    public function query(IssueType $type, ?User $user, ?IssueStatus $status = null): Query
    {
        $query = (new Query())->from(['issues' => IssueRecord::TABLE])->where(['issues.type' => $type->value]);

        if ($status !== null) {
            $query->andWhere(['issues.status' => $status->value]);
        } else {
            $query->andWhere(['not', ['issues.status' => IssueStatus::REMOVED->value]]);
        }

        if ($type !== IssueType::UNRESOLVED_REFERENCE) {
            $query->andWhere(['issues.volumeId' => AssetMonitor::getInstance()->getAccess()->viewableVolumeIds($user) ?: [0]]);
        }

        return $query;
    }

    /**
     * @return array<string, int> Issue type value => open count.
     */
    public function counts(?User $user): array
    {
        $counts = [];

        foreach (IssueType::cases() as $type) {
            $counts[$type->value] = (int)$this->query($type, $user, IssueStatus::OPEN)->count();
        }

        return $counts;
    }

    public function get(int $id): ?array
    {
        return (new Query())->from(IssueRecord::TABLE)->where(['id' => $id])->one() ?: null;
    }

    public function setStatus(int $id, IssueStatus $status): void
    {
        Db::update(IssueRecord::TABLE, ['status' => $status->value], ['id' => $id]);
    }

    public function unindexedBytes(?User $user): int
    {
        return (int)$this->query(IssueType::UNINDEXED, $user)->sum('[[issues.size]]');
    }
}
