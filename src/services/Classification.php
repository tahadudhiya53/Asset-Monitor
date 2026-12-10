<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\DetectorStatus;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\Reason;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\helpers\Classifier;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\ScanRecord;
use yii\base\Component;

/**
 * Applies {@see Classifier} to asset rows: the only writer of their usage columns.
 *
 * What the detectors of an asset's scan did comes from that scan's record: a required detector
 * that failed, did not run or was turned off makes the asset uncertain. When a scan ran every
 * detector for an asset (`$fullDetection`), the asset's `dateScanned` becomes the scan's start,
 * which is what cleanup's freshness check reads. Re-classifying after a content change keeps it.
 */
class Classification extends Component
{
    /** @var array<int, array{detectors: array<string, string>, dynamic: array<string, string>}> */
    private array $scans = [];

    /**
     * Classifies one batch of a scan's assets.
     *
     * @param list<int>|null $volumeIds
     * @param list<int>|null $assetIds
     * @return array{0: int|null, 1: int}
     */
    public function batch(int $scanId, ?array $volumeIds, ?array $assetIds, int $afterId, int $limit, string $scannedAt): array
    {
        $query = (new Query())
            ->select(['assetId'])
            ->from(AssetRecord::TABLE)
            ->where(['>', 'assetId', $afterId])
            ->andWhere(['scanId' => $scanId])
            ->orderBy(['assetId' => SORT_ASC])
            ->limit($limit);

        if ($assetIds !== null) {
            $query->andWhere(['assetId' => $assetIds ?: [0]]);
        } elseif ($volumeIds !== null) {
            $query->andWhere(['volumeId' => $volumeIds ?: [0]]);
        }

        $ids = array_map('intval', $query->column());
        $this->classifyAssets($ids, true, $scannedAt);

        return [$ids === [] ? null : end($ids), count($ids)];
    }

    /**
     * Classifies assets now, from the evidence stored for them.
     *
     * @param list<int> $assetIds
     * @param bool $fullDetection Whether every detector just ran for them (a scan), rather than
     *     some of their evidence being refreshed (a content change).
     */
    public function classifyAssets(array $assetIds, bool $fullDetection, ?string $scannedAt = null): void
    {
        if ($assetIds === []) {
            return;
        }

        $plugin = AssetMonitor::getInstance();
        $settings = $plugin->getSettings();
        $required = [];

        foreach ($plugin->getDetection()->all() as $handle => $detector) {
            if ($detector->isRequired()) {
                $required[$handle] = $detector::displayName();
            }
        }

        $volumes = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            $volumes[(int)$volume->id] = (string)$volume->handle;
        }

        $protection = $plugin->getProtection();
        $protection->reset();
        $now = Db::prepareDateForDb(new DateTime());

        foreach (array_chunk($assetIds, 500) as $chunk) {
            $rows = (new Query())
                ->select(['am.assetId', 'am.scanId', 'am.fileStatus', 'am.volumeId', 'assets.filename', 'folderPath' => 'folders.path'])
                ->from(['am' => AssetRecord::TABLE])
                ->innerJoin(['assets' => Table::ASSETS], '[[assets.id]] = [[am.assetId]]')
                ->leftJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
                ->where(['am.assetId' => $chunk])
                ->all();
            $evidence = $plugin->getUsages()->summaries(array_map(static fn(array $row): int => (int)$row['assetId'], $rows));

            foreach ($rows as $row) {
                $assetId = (int)$row['assetId'];
                $scan = $row['scanId'] !== null ? $this->scan((int)$row['scanId']) : null;
                $incomplete = [];
                $disabled = [];

                foreach ($required as $handle => $label) {
                    $status = DetectorStatus::tryFrom($scan['detectors'][$handle] ?? '') ?? DetectorStatus::PENDING;

                    if ($status === DetectorStatus::DISABLED) {
                        $disabled[] = $label;
                    } elseif ($status !== DetectorStatus::COMPLETED) {
                        $incomplete[] = $label;
                    }
                }

                $dynamic = null;

                if ($settings->dynamicReferencesUncertain && $scan !== null) {
                    $dynamic = $scan['dynamic'][(string)$row['volumeId']] ?? $scan['dynamic']['*'] ?? null;
                }

                $result = Classifier::classify(
                    scanned: $scan !== null,
                    evidence: $evidence[$assetId] ?? [],
                    fileStatus: FileStatus::tryFrom((string)$row['fileStatus']) ?? FileStatus::UNKNOWN,
                    incompleteDetectors: $incomplete,
                    disabledDetectors: $disabled,
                    dynamicReference: $dynamic,
                );

                $columns = [
                    'usageStatus' => $result['status']->value,
                    'reasonCode' => $result['reason']->value,
                    'reasonParams' => $result['params'] === [] ? null : Json::encode($result['params']),
                    'usageCount' => $result['usageCount'],
                    'liveUsageCount' => $result['liveUsageCount'],
                    'isProtected' => $protection->matchingRule([
                        'id' => $assetId,
                        'volumeId' => (int)$row['volumeId'],
                        'volumeHandle' => $volumes[(int)$row['volumeId']] ?? '',
                        'folderPath' => (string)($row['folderPath'] ?? ''),
                        'filename' => (string)$row['filename'],
                    ]) !== null,
                    'stale' => false,
                    'staleSince' => null,
                    'dateClassified' => $now,
                ];

                if ($fullDetection) {
                    $columns['detectorsComplete'] = $scan !== null && $incomplete === [] && $disabled === [];
                    $columns['dateScanned'] = $scannedAt ?? $now;
                }

                Db::update(AssetRecord::TABLE, $columns, ['assetId' => $assetId], [], false);
            }
        }
    }

    /**
     * What a scan's detectors did, and the volumes a template queries dynamically.
     *
     * @return array{detectors: array<string, string>, dynamic: array<string, string>}|null
     */
    private function scan(int $scanId): ?array
    {
        if (!isset($this->scans[$scanId])) {
            $row = (new Query())->select(['detectors', 'dynamicReferences'])->from(ScanRecord::TABLE)->where(['id' => $scanId])->one();

            if (!$row) {
                return null;
            }

            $this->scans[$scanId] = [
                'detectors' => (array)(Json::decodeIfJson((string)$row['detectors']) ?: []),
                'dynamic' => (array)(Json::decodeIfJson((string)$row['dynamicReferences']) ?: []),
            ];
        }

        return $this->scans[$scanId];
    }

    public function reset(): void
    {
        $this->scans = [];
    }

    /**
     * Classifies assets marked stale by content changes, a batch at a time.
     */
    public function classifyStale(int $limit = 500): int
    {
        $ids = array_map('intval', (new Query())->select(['assetId'])->from(AssetRecord::TABLE)->where(['stale' => true])->limit($limit)->column());
        $this->classifyAssets($ids, false);

        return count($ids);
    }

    /**
     * The reason behind an asset's status, as people read it.
     */
    public static function reasonText(?string $code, ?string $params): string
    {
        $reason = Reason::tryFrom((string)$code);

        if ($reason === null) {
            return UsageStatus::NOT_SCANNED->description();
        }

        $decoded = $params !== null ? Json::decodeIfJson($params) : [];

        return $reason->label(is_array($decoded) ? $decoded : []);
    }
}
