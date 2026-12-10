<?php

namespace Tahadudhiya\AssetMonitor\detectors;

use Tahadudhiya\AssetMonitor\models\ScanContext;

/**
 * A detector whose references live in Craft elements, so it can look again at only the elements
 * that were saved or deleted, without a full pass.
 */
interface ElementSourceDetectorInterface extends UsageDetectorInterface
{
    /**
     * Records the references held by these elements now. Their earlier evidence has already been
     * removed.
     *
     * @param list<int> $elementIds
     * @return list<int> The assets referenced.
     */
    public function detectForElements(array $elementIds, ScanContext $context): array;
}
