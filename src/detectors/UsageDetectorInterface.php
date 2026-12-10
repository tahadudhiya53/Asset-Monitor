<?php

namespace Tahadudhiya\AssetMonitor\detectors;

use craft\elements\Asset;
use Tahadudhiya\AssetMonitor\models\DetectorBatch;
use Tahadudhiya\AssetMonitor\models\ScanContext;

/**
 * A usage detector: one way of finding where assets are referenced.
 *
 * Asset Monitor runs every enabled detector during a scan, a batch per queue job: {@see detect()}
 * is called with the cursor it last returned until it returns a batch without one. Evidence goes to
 * {@see \Tahadudhiya\AssetMonitor\services\Usages::record()}; anything it can't resolve becomes a
 * warning, never silence.
 *
 * A required detector must complete for an asset to be classified potentially unused: if it fails,
 * every asset in the scan becomes uncertain. Register a detector with
 * {@see \Tahadudhiya\AssetMonitor\services\Detection::EVENT_REGISTER_DETECTORS}. Detectors must
 * never write to assets, files or content, and must not run code they read.
 */
interface UsageDetectorInterface
{
    /** A unique handle, such as `relations`. Lower case letters, numbers and dashes. */
    public static function handle(): string;

    public static function displayName(): string;

    /** Whether it runs at all (its setting may turn it off). */
    public function isEnabled(): bool;

    /**
     * Whether an asset may only be called potentially unused after this detector completed. A
     * required detector that is turned off makes assets uncertain.
     */
    public function isRequired(): bool;

    /** About how many items {@see detect()} will read in all, for progress. */
    public function count(ScanContext $context): int;

    /** Reads one batch, starting after $cursor (null the first time). */
    public function detect(ScanContext $context, mixed $cursor, int $limit): DetectorBatch;

    /**
     * Where the asset is referenced right now, read directly rather than from stored evidence:
     * cleanup calls it immediately before anything is removed. One label per kind of reference;
     * an empty list means nothing was found.
     *
     * @return list<string>
     */
    public function currentUses(Asset $asset): array;
}
