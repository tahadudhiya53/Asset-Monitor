<?php

namespace Tahadudhiya\AssetMonitor\models;

use Tahadudhiya\AssetMonitor\helpers\AssetPathResolver;

/**
 * What a detector needs to know about the scan it is part of.
 */
final class ScanContext
{
    /** @var array<int, true>|null */
    private ?array $assetSet;

    /** @var array<int, true>|null */
    private ?array $volumeSet;

    /**
     * @param list<int>|null $volumeIds Volumes in scope; null for every scanned volume.
     * @param list<int>|null $assetIds Assets in scope; null for every asset in the volumes.
     */
    public function __construct(
        public readonly ?int $scanId,
        public readonly string $startedAt,
        public readonly ?array $volumeIds,
        public readonly ?array $assetIds,
        public readonly AssetPathResolver $resolver,
    ) {
        $this->assetSet = $assetIds !== null ? array_fill_keys($assetIds, true) : null;
        $this->volumeSet = $volumeIds !== null ? array_fill_keys($volumeIds, true) : null;
    }

    /** Whether an asset in a volume is part of this scan. */
    public function covers(int $assetId, int $volumeId): bool
    {
        if ($this->assetSet !== null) {
            return isset($this->assetSet[$assetId]);
        }

        return $this->volumeSet === null || isset($this->volumeSet[$volumeId]);
    }

    /**
     * @return array{volumeIds?: list<int>|null, assetIds?: list<int>|null}
     */
    public function scope(): array
    {
        return ['volumeIds' => $this->volumeIds, 'assetIds' => $this->assetIds];
    }
}
