<?php

namespace Tahadudhiya\AssetMonitor\models;

use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceState;
use Tahadudhiya\AssetMonitor\enums\SourceType;

/**
 * One reference to one asset, as a detector found it. Detectors (built-in or registered by other
 * plugins) hand these to {@see \Tahadudhiya\AssetMonitor\services\Usages::record()}.
 *
 * Only identifiers and short descriptions go here, never the content that holds the reference.
 */
final class Evidence
{
    public function __construct(
        public readonly int $assetId,
        public readonly SourceType $sourceType,
        public readonly string $detector,
        public readonly string $method,
        public readonly Confidence $confidence,
        public readonly SourceState $sourceState = SourceState::LIVE,
        public readonly ?int $sourceElementId = null,
        public readonly ?int $rootElementId = null,
        public readonly ?int $sourceSiteId = null,
        public readonly ?int $fieldId = null,
        public readonly ?string $fieldHandle = null,
        public readonly ?string $fieldName = null,
        public readonly ?string $location = null,
        public readonly ?string $context = null,
    ) {
    }

    /** What identifies this reference, so a rescan updates it instead of adding another. */
    public function key(): string
    {
        return sha1(implode('|', [
            $this->assetId,
            $this->detector,
            $this->method,
            $this->sourceElementId ?? '-',
            $this->sourceSiteId ?? '*',
            $this->fieldId ?? $this->fieldHandle ?? '-',
            $this->location ?? '-',
        ]));
    }
}
