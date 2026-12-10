<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\helpers\Db;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\detectors\ContentDetector;
use Tahadudhiya\AssetMonitor\detectors\ElementSourceDetectorInterface;
use Tahadudhiya\AssetMonitor\detectors\RelationsDetector;
use Tahadudhiya\AssetMonitor\detectors\TemplateDetector;
use Tahadudhiya\AssetMonitor\detectors\UsageDetectorInterface;
use Tahadudhiya\AssetMonitor\detectors\UserPhotoDetector;
use Tahadudhiya\AssetMonitor\events\RegisterDetectorsEvent;
use Tahadudhiya\AssetMonitor\models\ScanContext;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\ChangeRecord;
use Tahadudhiya\AssetMonitor\records\UsageRecord;
use yii\base\Component;

/**
 * The usage detectors, and what runs them outside a full pass: the live check before cleanup and
 * the processing of content changes Craft reported.
 */
class Detection extends Component
{
    /** @event RegisterDetectorsEvent Add detectors. */
    public const EVENT_REGISTER_DETECTORS = 'registerDetectors';

    /** @var array<string, UsageDetectorInterface>|null */
    private ?array $detectors = null;

    /**
     * Every registered detector, built-in first, by handle.
     *
     * @return array<string, UsageDetectorInterface>
     */
    public function all(): array
    {
        if ($this->detectors !== null) {
            return $this->detectors;
        }

        $event = new RegisterDetectorsEvent([
            'detectors' => [RelationsDetector::class, ContentDetector::class, UserPhotoDetector::class, TemplateDetector::class],
        ]);

        if ($this->hasEventHandlers(self::EVENT_REGISTER_DETECTORS)) {
            $this->trigger(self::EVENT_REGISTER_DETECTORS, $event);
        }

        $this->detectors = [];

        foreach ($event->detectors as $detector) {
            if (is_string($detector) && is_subclass_of($detector, UsageDetectorInterface::class)) {
                $detector = new $detector();
            }

            if (!$detector instanceof UsageDetectorInterface) {
                Craft::warning('Asset Monitor ignored a registered detector that is not a UsageDetectorInterface.', __METHOD__);
                continue;
            }

            $handle = $detector::handle();

            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $handle) || isset($this->detectors[$handle])) {
                Craft::warning("Asset Monitor ignored the detector “{$handle}”: its handle is invalid or already taken.", __METHOD__);
                continue;
            }

            $this->detectors[$handle] = $detector;
        }

        return $this->detectors;
    }

    public function get(string $handle): ?UsageDetectorInterface
    {
        return $this->all()[$handle] ?? null;
    }

    /**
     * Handles of detectors a scan runs, in order.
     *
     * @return list<string>
     */
    public function enabledHandles(): array
    {
        return array_keys(array_filter($this->all(), static fn(UsageDetectorInterface $detector): bool => $detector->isEnabled()));
    }

    /**
     * Labels of required detectors that are turned off: while any is, no asset can be called
     * potentially unused.
     *
     * @return list<string>
     */
    public function disabledRequired(): array
    {
        $labels = [];

        foreach ($this->all() as $detector) {
            if ($detector->isRequired() && !$detector->isEnabled()) {
                $labels[] = $detector::displayName();
            }
        }

        return $labels;
    }

    /**
     * Where an asset is referenced right now, read directly from Craft and the stored evidence of
     * detectors that only run during scans (the website crawl). Cleanup calls it immediately before
     * removing anything; a detector that fails here blocks the cleanup.
     *
     * @return list<string>
     */
    public function currentUses(Asset $asset): array
    {
        $uses = [];

        foreach ($this->all() as $detector) {
            try {
                array_push($uses, ...$detector->currentUses($asset));
            } catch (\Throwable $exception) {
                Craft::error(sprintf('Asset Monitor’s %s check failed for asset %d: %s', $detector::handle(), $asset->id, $exception->getMessage()), __METHOD__);
                $uses[] = Craft::t('asset-monitor', '{detector} could not be checked', ['detector' => $detector::displayName()]);
            }
        }

        // Evidence from detectors not registered here (the crawl, or one since removed).
        $other = (new Query())
            ->select(['detector', 'n' => 'COUNT(*)'])
            ->from(UsageRecord::TABLE)
            ->where(['assetId' => $asset->id])
            ->andWhere(['not', ['detector' => array_keys($this->all())]])
            ->andWhere(['not', ['confidence' => 'low']])
            ->groupBy(['detector'])
            ->all();

        foreach ($other as $row) {
            $uses[] = Craft::t('asset-monitor', '{detector}: {count, number}', ['detector' => $row['detector'] === 'frontend' ? Craft::t('asset-monitor', 'Website pages') : $row['detector'], 'count' => (int)$row['n']]);
        }

        return $uses;
    }

    /**
     * Remembers that elements changed, so their references are read again in the background.
     * Called with the IDs collected during a request, once, when it ends.
     *
     * @param list<int> $elementIds
     */
    public function rememberChanges(array $elementIds): void
    {
        foreach (array_chunk(array_values(array_unique($elementIds)), 500) as $chunk) {
            $known = array_map('intval', (new Query())->select(['elementId'])->from(ChangeRecord::TABLE)->where(['elementId' => $chunk])->column());
            $new = array_values(array_diff($chunk, $known));

            if ($new !== []) {
                try {
                    Db::batchInsert(ChangeRecord::TABLE, ['elementId'], array_map(static fn(int $id): array => [$id], $new));
                } catch (\yii\db\IntegrityException) {
                    // Another request recorded some of them meanwhile: one at a time, skipping those.
                    foreach ($new as $id) {
                        Db::upsert(ChangeRecord::TABLE, ['elementId' => $id], ['elementId' => $id]);
                    }
                }
            }

            // Assets whose evidence came from these elements may have lost it: not current until read again.
            $assetIds = (new Query())->select(['assetId'])->distinct()->from(UsageRecord::TABLE)->where(['or', ['sourceElementId' => $chunk], ['rootElementId' => $chunk]])->column();
            $assetIds = array_merge($assetIds, (new Query())->select(['id'])->from(Table::ASSETS)->where(['id' => $chunk])->column());

            foreach (array_chunk($assetIds, 1000) as $assets) {
                Db::update(AssetRecord::TABLE, ['stale' => true, 'staleSince' => Db::prepareDateForDb(new \DateTime())], ['assetId' => $assets, 'stale' => false], [], false);
            }
        }
    }

    public function pendingChanges(): int
    {
        return (int)(new Query())->from(ChangeRecord::TABLE)->count();
    }

    /**
     * Reads the references of up to $limit changed elements again, and refreshes the assets
     * involved. Returns how many changes were processed; the caller repeats while any remain.
     */
    public function processChanges(int $limit): int
    {
        $plugin = AssetMonitor::getInstance();
        $rows = (new Query())->select(['id', 'elementId'])->from(ChangeRecord::TABLE)->orderBy(['id' => SORT_ASC])->limit($limit)->all();

        if ($rows === []) {
            return 0;
        }

        $elementIds = array_map(static fn(array $row): int => (int)$row['elementId'], $rows);

        $assetIds = array_map('intval', (new Query())->select(['id'])->from(Table::ASSETS)->where(['id' => $elementIds])->column());
        $others = array_values(array_diff($elementIds, $assetIds));
        $affected = $assetIds;

        // Assets that changed: read again (file, size, hash), and forget them if gone or trashed.
        if ($assetIds !== []) {
            $plugin->getInventory()->refresh($assetIds);
        }

        // Content that changed: forget what it referenced, then read it again.
        $elementDetectors = array_filter($this->all(), static fn(UsageDetectorInterface $detector): bool => $detector instanceof ElementSourceDetectorInterface && $detector->isEnabled());

        if ($others !== [] && $elementDetectors !== []) {
            array_push($affected, ...$plugin->getUsages()->forgetSources($others, array_keys($elementDetectors)));
            $context = new ScanContext(null, Db::prepareDateForDb(new \DateTime()), null, null, $plugin->getAssetLookup()->resolver());

            foreach ($elementDetectors as $detector) {
                /** @var ElementSourceDetectorInterface $detector */
                array_push($affected, ...$detector->detectForElements($others, $context));
            }
        }

        $plugin->getClassification()->classifyAssets(array_values(array_unique($affected)), false);

        // Only now: if anything above failed, the changes are still there for the retry.
        Db::delete(ChangeRecord::TABLE, ['id' => array_column($rows, 'id')]);

        return count($rows);
    }
}
