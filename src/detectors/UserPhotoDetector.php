<?php

namespace Tahadudhiya\AssetMonitor\detectors;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceState;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\models\DetectorBatch;
use Tahadudhiya\AssetMonitor\models\Evidence;
use Tahadudhiya\AssetMonitor\models\ScanContext;

/** User photos: Craft keeps them as `users.photoId`, not as relations. */
class UserPhotoDetector extends BaseDetector implements ElementSourceDetectorInterface
{
    public static function handle(): string
    {
        return 'user-photos';
    }

    public static function displayName(): string
    {
        return Craft::t('asset-monitor', 'User photos');
    }

    public function count(ScanContext $context): int
    {
        return (int)$this->query($context)->count();
    }

    public function detect(ScanContext $context, mixed $cursor, int $limit): DetectorBatch
    {
        $rows = $this->query($context)
            ->select(['users.id', 'users.photoId', 'elements.dateDeleted'])
            ->andWhere(['>', 'users.id', (int)$cursor])
            ->orderBy(['users.id' => SORT_ASC])
            ->limit($limit)
            ->all();

        $this->record($rows, $context->scanId);

        return new DetectorBatch($rows === [] ? null : (int)end($rows)['id'], count($rows), count($rows));
    }

    public function detectForElements(array $elementIds, ScanContext $context): array
    {
        $rows = $this->query(null)
            ->select(['users.id', 'users.photoId', 'elements.dateDeleted'])
            ->andWhere(['users.id' => $elementIds])
            ->all();
        $this->record($rows, $context->scanId);

        return array_map(static fn(array $row): int => (int)$row['photoId'], $rows);
    }

    public function currentUses(Asset $asset): array
    {
        $count = (int)(new Query())->from(Table::USERS)->where(['photoId' => $asset->id])->count();

        return $count > 0 ? [Craft::t('asset-monitor', 'User photo of {count, number} {count, plural, =1{user} other{users}}', ['count' => $count])] : [];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function record(array $rows, ?int $scanId): void
    {
        $evidence = [];

        foreach ($rows as $row) {
            $evidence[] = new Evidence(
                assetId: (int)$row['photoId'],
                sourceType: SourceType::USER_PHOTO,
                detector: self::handle(),
                method: 'user-photo',
                confidence: Confidence::HIGH,
                sourceState: $row['dateDeleted'] !== null ? SourceState::TRASHED : SourceState::LIVE,
                sourceElementId: (int)$row['id'],
                rootElementId: (int)$row['id'],
            );
        }

        AssetMonitor::getInstance()->getUsages()->recordAll($evidence, $scanId);
    }

    private function query(?ScanContext $context): Query
    {
        $query = (new Query())
            ->from(['users' => Table::USERS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[users.id]]')
            ->innerJoin(['assets' => Table::ASSETS], '[[assets.id]] = [[users.photoId]]')
            ->where(['not', ['users.photoId' => null]]);

        if ($context?->assetIds !== null) {
            $query->andWhere(['users.photoId' => $context->assetIds]);
        } elseif ($context?->volumeIds !== null) {
            $query->andWhere(['assets.volumeId' => $context->volumeIds]);
        }

        return $query;
    }
}
