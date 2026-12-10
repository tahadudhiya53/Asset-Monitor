<?php

namespace Tahadudhiya\AssetMonitor\models;

/** What one batch of a detector did. */
final class DetectorBatch
{
    /**
     * @param mixed $cursor Where the next batch starts; null when the detector has finished.
     * @param list<string> $warnings Things that could not be read or resolved, for the scan's report.
     * @param array<string, string> $dynamicReferences Volume ID (or "*" for any) => where a dynamic query is.
     */
    public function __construct(
        public readonly mixed $cursor,
        public readonly int $processed,
        public readonly int $found = 0,
        public readonly array $warnings = [],
        public readonly array $dynamicReferences = [],
        public readonly ?string $fingerprint = null,
    ) {
    }

    public function isDone(): bool
    {
        return $this->cursor === null;
    }
}
