<?php

namespace Tahadudhiya\AssetMonitor\detectors;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\models\DetectorBatch;
use Tahadudhiya\AssetMonitor\models\Evidence;
use Tahadudhiya\AssetMonitor\models\ScanContext;

/**
 * References Craft records itself: every relational field (Assets fields in entries, nested
 * entries at any depth, categories, global sets, users, other assets, and elements from other
 * plugins) stores its relations in Craft's `relations` table. Read with read-only queries, in ID
 * order, a batch at a time; each relation's source is resolved to current content, a draft, a
 * revision or the trash ({@see \Tahadudhiya\AssetMonitor\services\ElementStates}).
 */
class RelationsDetector extends BaseDetector implements ElementSourceDetectorInterface
{
    public static function handle(): string
    {
        return 'relations';
    }

    public static function displayName(): string
    {
        return Craft::t('asset-monitor', 'Relation fields');
    }

    public function count(ScanContext $context): int
    {
        return (int)$this->query($context)->count();
    }

    public function detect(ScanContext $context, mixed $cursor, int $limit): DetectorBatch
    {
        $rows = $this->query($context)
            ->select(['relations.id', 'relations.sourceId', 'relations.sourceSiteId', 'relations.targetId', 'relations.fieldId'])
            ->andWhere(['>', 'relations.id', (int)$cursor])
            ->orderBy(['relations.id' => SORT_ASC])
            ->limit($limit)
            ->all();

        $found = $this->record($rows, $context->scanId);

        return new DetectorBatch($rows === [] ? null : (int)end($rows)['id'], count($rows), $found);
    }

    public function detectForElements(array $elementIds, ScanContext $context): array
    {
        $assetIds = [];

        foreach (array_chunk($elementIds, 500) as $chunk) {
            $rows = $this->query(null)
                ->select(['relations.id', 'relations.sourceId', 'relations.sourceSiteId', 'relations.targetId', 'relations.fieldId'])
                ->andWhere(['relations.sourceId' => $chunk])
                ->all();
            $this->record($rows, $context->scanId);
            array_push($assetIds, ...array_map(static fn(array $row): int => (int)$row['targetId'], $rows));
        }

        return array_values(array_unique($assetIds));
    }

    public function currentUses(Asset $asset): array
    {
        $sources = array_map('intval', (new Query())
            ->select(['sourceId'])
            ->from(Table::RELATIONS)
            ->where(['targetId' => $asset->id])
            ->column());

        return self::useLabels(Craft::t('asset-monitor', 'Relation fields'), self::countStates($sources));
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function record(array $rows, ?int $scanId): int
    {
        if ($rows === []) {
            return 0;
        }

        $plugin = AssetMonitor::getInstance();
        $states = $plugin->getElementStates()->resolve(array_map(static fn(array $row): int => (int)$row['sourceId'], $rows));
        $fields = $plugin->getFieldMap();
        $evidence = [];

        foreach ($rows as $row) {
            $state = $states[(int)$row['sourceId']] ?? null;

            if ($state === null) {
                continue;
            }

            $field = $fields->forId($row['fieldId'] !== null ? (int)$row['fieldId'] : null);
            $evidence[] = new Evidence(
                assetId: (int)$row['targetId'],
                sourceType: SourceType::RELATION,
                detector: self::handle(),
                method: 'relation',
                confidence: Confidence::HIGH,
                sourceState: $state['state'],
                sourceElementId: (int)$row['sourceId'],
                rootElementId: $state['rootId'],
                sourceSiteId: $row['sourceSiteId'] !== null ? (int)$row['sourceSiteId'] : null,
                fieldId: $field['id'] ?? ($row['fieldId'] !== null ? (int)$row['fieldId'] : null),
                fieldHandle: $field['handle'] ?? null,
                fieldName: $field['name'] ?? null,
            );
        }

        return $plugin->getUsages()->recordAll($evidence, $scanId);
    }

    /** Relations to assets that are not in the trash, limited to the scan's scope. */
    private function query(?ScanContext $context): Query
    {
        $query = (new Query())
            ->from(['relations' => Table::RELATIONS])
            ->innerJoin(['assets' => Table::ASSETS], '[[assets.id]] = [[relations.targetId]]')
            ->innerJoin(['targets' => Table::ELEMENTS], '[[targets.id]] = [[relations.targetId]]')
            ->where(['targets.dateDeleted' => null]);

        if ($context?->assetIds !== null) {
            $query->andWhere(['relations.targetId' => $context->assetIds]);
        } elseif ($context?->volumeIds !== null) {
            $query->andWhere(['assets.volumeId' => $context->volumeIds]);
        }

        return $query;
    }
}
