<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * Why an asset got its usage status. Stored with the asset as a code plus parameters, so the
 * explanation is shown in the reader's language and is never lost.
 */
enum Reason: string
{
    case USED = 'used';
    case DRAFT_ONLY = 'draft-only';
    case REVISION_ONLY = 'revision-only';
    case TRASHED_ONLY = 'trashed-only';
    case LOW_CONFIDENCE = 'low-confidence';
    case DYNAMIC_REFERENCE = 'dynamic-reference';
    case DETECTOR_INCOMPLETE = 'detector-incomplete';
    case DETECTOR_DISABLED = 'detector-disabled';
    case FILE_INACCESSIBLE = 'file-inaccessible';
    case NO_USAGE = 'no-usage';
    case NOT_SCANNED = 'not-scanned';

    /**
     * @param array<string, scalar> $params
     */
    public function label(array $params = []): string
    {
        return match ($this) {
            self::USED => Craft::t('asset-monitor', 'Referenced {count, number} {count, plural, =1{time} other{times}} ({sources}).', $params + ['count' => 0, 'sources' => '']),
            self::DRAFT_ONLY => Craft::t('asset-monitor', 'Referenced only by {count, number} {count, plural, =1{draft} other{drafts}}.', $params + ['count' => 0]),
            self::REVISION_ONLY => Craft::t('asset-monitor', 'Referenced only by {count, number} earlier {count, plural, =1{revision} other{revisions}}.', $params + ['count' => 0]),
            self::TRASHED_ONLY => Craft::t('asset-monitor', 'Referenced only by content in the trash, which can still be restored.'),
            self::LOW_CONFIDENCE => Craft::t('asset-monitor', 'A possible reference was found ({methods}) that can’t be confirmed.', $params + ['methods' => '']),
            self::DYNAMIC_REFERENCE => Craft::t('asset-monitor', 'A template queries this volume with values only known when the page renders ({location}).', $params + ['location' => '']),
            self::DETECTOR_INCOMPLETE => Craft::t('asset-monitor', 'These checks did not finish: {detectors}.', $params + ['detectors' => '']),
            self::DETECTOR_DISABLED => Craft::t('asset-monitor', 'These checks are turned off in the settings: {detectors}.', $params + ['detectors' => '']),
            self::FILE_INACCESSIBLE => Craft::t('asset-monitor', 'The file could not be checked: {status}.', $params + ['status' => '']),
            self::NO_USAGE => Craft::t('asset-monitor', 'Every check finished and found no reference.'),
            self::NOT_SCANNED => Craft::t('asset-monitor', 'Not looked at by a completed scan yet.'),
        };
    }
}
