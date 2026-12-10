<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceState;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\models\Evidence;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\UsageRecord;
use yii\base\Component;

/**
 * Usage evidence: the only writer of `assetmonitor_usages`.
 *
 * Every detector records what it finds here. A row's `dateUpdated` is when the reference was last
 * found; once a detector has finished a pass, rows it did not refresh are removed
 * ({@see prune()}), so evidence never outlives the reference.
 */
class Usages extends Component
{
    public function record(Evidence $evidence, ?int $scanId = null): void
    {
        Db::upsert(UsageRecord::TABLE, [
            'usageKey' => $evidence->key(),
            'assetId' => $evidence->assetId,
            'sourceType' => $evidence->sourceType->value,
            'detector' => mb_substr($evidence->detector, 0, 64),
            'method' => mb_substr($evidence->method, 0, 32),
            'confidence' => $evidence->confidence->value,
            'sourceState' => $evidence->sourceState->value,
            'sourceElementId' => $evidence->sourceElementId,
            'rootElementId' => $evidence->rootElementId,
            'sourceSiteId' => $evidence->sourceSiteId,
            'fieldId' => $evidence->fieldId,
            'fieldHandle' => $evidence->fieldHandle !== null ? mb_substr($evidence->fieldHandle, 0, 64) : null,
            'fieldName' => $evidence->fieldName !== null ? mb_substr($evidence->fieldName, 0, 255) : null,
            'location' => $evidence->location !== null ? mb_substr($evidence->location, 0, 500) : null,
            'context' => $evidence->context !== null ? mb_substr($evidence->context, 0, 255) : null,
            'scanId' => $scanId,
        ], [
            'sourceState' => $evidence->sourceState->value,
            'confidence' => $evidence->confidence->value,
            'rootElementId' => $evidence->rootElementId,
            'fieldName' => $evidence->fieldName !== null ? mb_substr($evidence->fieldName, 0, 255) : null,
            'context' => $evidence->context !== null ? mb_substr($evidence->context, 0, 255) : null,
            'scanId' => $scanId,
        ]);
    }

    /**
     * @param iterable<Evidence> $evidence
     */
    public function recordAll(iterable $evidence, ?int $scanId = null): int
    {
        $count = 0;
        $seen = [];

        foreach ($evidence as $item) {
            $key = $item->key();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $this->record($item, $scanId);
            $count++;
        }

        return $count;
    }

    /**
     * Removes a detector's evidence it did not find again since $since, within a scan's scope.
     * The assets whose evidence is removed are marked stale first, so they are classified again.
     *
     * @param array{volumeIds?: list<int>|null, assetIds?: list<int>|null} $scope
     */
    public function prune(string $detector, string $since, array $scope = []): int
    {
        $condition = ['and', ['detector' => $detector], ['<', 'dateUpdated', $since]];

        if (!empty($scope['assetIds'])) {
            $condition[] = ['assetId' => $scope['assetIds']];
        } elseif (!empty($scope['volumeIds'])) {
            $condition[] = ['in', 'assetId', (new Query())->select(['id'])->from(\craft\db\Table::ASSETS)->where(['volumeId' => $scope['volumeIds']])];
        }

        $assetIds = (new Query())->select(['assetId'])->distinct()->from(UsageRecord::TABLE)->where($condition)->column();

        foreach (array_chunk($assetIds, 1000) as $chunk) {
            Db::update(AssetRecord::TABLE, ['stale' => true], ['assetId' => $chunk], [], false);
        }

        return Db::delete(UsageRecord::TABLE, $condition);
    }

    /**
     * Removes the evidence that came from some elements (content that was saved or deleted), and
     * returns the assets it pointed at, which need classifying again.
     *
     * @param list<int> $elementIds
     * @param list<string> $detectors
     * @return list<int>
     */
    public function forgetSources(array $elementIds, array $detectors): array
    {
        if ($elementIds === []) {
            return [];
        }

        $assetIds = [];

        foreach (array_chunk($elementIds, 1000) as $chunk) {
            $condition = ['and', ['detector' => $detectors], ['or', ['sourceElementId' => $chunk], ['rootElementId' => $chunk]]];
            array_push($assetIds, ...array_map('intval', (new Query())->select(['assetId'])->distinct()->from(UsageRecord::TABLE)->where($condition)->column()));
            Db::delete(UsageRecord::TABLE, $condition);
        }

        return array_values(array_unique($assetIds));
    }

    /**
     * What classification needs for a batch of assets: each asset's evidence, reduced to type,
     * state, confidence and method.
     *
     * @param list<int> $assetIds
     * @return array<int, list<array{sourceType: string, sourceState: string, confidence: string, method: string}>>
     */
    public function summaries(array $assetIds): array
    {
        $result = [];

        if ($assetIds === []) {
            return $result;
        }

        $rows = (new Query())
            ->select(['assetId', 'sourceType', 'sourceState', 'confidence', 'method'])
            ->from(UsageRecord::TABLE)
            ->where(['assetId' => $assetIds])
            ->all();

        foreach ($rows as $row) {
            $result[(int)$row['assetId']][] = [
                'sourceType' => (string)$row['sourceType'],
                'sourceState' => (string)$row['sourceState'],
                'confidence' => (string)$row['confidence'],
                'method' => (string)$row['method'],
            ];
        }

        return $result;
    }

    /**
     * One asset's evidence for people to read, with links to edit the content when the viewer
     * may. Content the viewer may not see is named only by its type.
     *
     * @return list<array<string, mixed>>
     */
    public function forAsset(int $assetId, ?User $user, int $limit = 200): array
    {
        $rows = (new Query())
            ->from(UsageRecord::TABLE)
            ->where(['assetId' => $assetId])
            ->orderBy(['sourceState' => SORT_ASC, 'sourceType' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($limit)
            ->all();

        return $this->present($rows, $user);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function present(array $rows, ?User $user): array
    {
        $elements = $this->loadElements(array_merge(array_column($rows, 'rootElementId'), array_column($rows, 'sourceElementId')));
        $sites = Craft::$app->getSites();
        $result = [];

        foreach ($rows as $row) {
            $root = $elements[(int)($row['rootElementId'] ?? 0)] ?? $elements[(int)($row['sourceElementId'] ?? 0)] ?? null;
            $source = $elements[(int)($row['sourceElementId'] ?? 0)] ?? null;
            $visible = $root !== null && ($user === null || Craft::$app->getElements()->canView($root, $user));
            $hidden = $root !== null && !$visible;

            $result[] = [
                'id' => (int)$row['id'],
                'assetId' => (int)$row['assetId'],
                'sourceType' => SourceType::tryFrom((string)$row['sourceType']) ?? SourceType::CUSTOM,
                'sourceState' => SourceState::tryFrom((string)$row['sourceState']) ?? SourceState::LIVE,
                'confidence' => Confidence::tryFrom((string)$row['confidence']) ?? Confidence::LOW,
                'detector' => (string)$row['detector'],
                'method' => (string)$row['method'],
                'elementType' => $root !== null ? $root::displayName() : null,
                'title' => $hidden ? Craft::t('asset-monitor', 'Content you can’t see') : ($root !== null ? $root->getUiLabel() : null),
                'nestedIn' => $visible && $source !== null && $source->id !== $root->id ? $source->getUiLabel() : null,
                'cpEditUrl' => $visible && Craft::$app->getElements()->canSave($root, $user) ? $root->getCpEditUrl() : null,
                'fieldName' => $hidden ? null : $row['fieldName'],
                'fieldHandle' => $hidden ? null : $row['fieldHandle'],
                'site' => $row['sourceSiteId'] !== null ? $sites->getSiteById((int)$row['sourceSiteId'])?->getName() : null,
                'location' => $row['location'],
                'context' => $row['context'],
                'lastDetected' => $row['dateUpdated'],
            ];
        }

        return $result;
    }

    /**
     * @param list<mixed> $ids
     * @return array<int, ElementInterface>
     */
    private function loadElements(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $elements = [];
        $service = Craft::$app->getElements();
        $byType = [];

        foreach ($ids as $id) {
            $type = $service->getElementTypeById($id);

            if ($type !== null) {
                $byType[$type][] = $id;
            }
        }

        foreach ($byType as $type => $typeIds) {
            /** @var class-string<ElementInterface> $type */
            $query = $type::find()->id($typeIds)->status(null)->drafts(null)->revisions(null)->trashed(null)->site('*')->unique();

            foreach ($query->all() as $element) {
                $elements[(int)$element->id] = $element;
            }
        }

        return $elements;
    }

    /**
     * Evidence in a list, for the Asset Usage page and its export.
     *
     * @param array{sourceType?: string|null, sourceState?: string|null, confidence?: string|null, detector?: string|null, siteId?: int|null, search?: string|null} $filters
     */
    public function listQuery(array $filters, ?User $user): Query
    {
        $query = (new Query())
            ->from(['usages' => UsageRecord::TABLE])
            ->innerJoin(['assets' => \craft\db\Table::ASSETS], '[[assets.id]] = [[usages.assetId]]')
            ->innerJoin(['elements' => \craft\db\Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->where(['elements.dateDeleted' => null])
            ->andWhere(AssetMonitor::getInstance()->getAccess()->condition($user));

        foreach (['sourceType', 'sourceState', 'confidence', 'detector'] as $column) {
            if (!empty($filters[$column])) {
                $query->andWhere(["usages.$column" => $filters[$column]]);
            }
        }

        if (!empty($filters['siteId'])) {
            $query->andWhere(['usages.sourceSiteId' => $filters['siteId']]);
        }

        if (!empty($filters['search'])) {
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $query->andWhere(['or', [$like, 'assets.filename', $filters['search']], [$like, 'usages.fieldName', $filters['search']], [$like, 'usages.location', $filters['search']]]);
        }

        return $query;
    }

    /**
     * Counts by source type, for the usage page's summary.
     *
     * @return array<string, int>
     */
    public function countsByType(?User $user): array
    {
        return array_map('intval', $this->listQuery([], $user)
            ->select(['n' => 'COUNT(*)', 'usages.sourceType'])
            ->groupBy(['usages.sourceType'])
            ->indexBy('sourceType')
            ->column());
    }
}
