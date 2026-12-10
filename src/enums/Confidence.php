<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * How sure a detector is that a reference really points at the asset.
 *
 * High: Craft recorded it (a relation, a reference tag, a user photo). Medium: a URL or path that
 * resolves to exactly this asset. Low: a file name that matches, or a query whose result depends on
 * values only known when a page renders. Low evidence never counts as use, but it makes an asset
 * uncertain, so it is never offered for cleanup.
 */
enum Confidence: string
{
    case HIGH = 'high';
    case MEDIUM = 'medium';
    case LOW = 'low';

    public function label(): string
    {
        return match ($this) {
            self::HIGH => Craft::t('asset-monitor', 'High'),
            self::MEDIUM => Craft::t('asset-monitor', 'Medium'),
            self::LOW => Craft::t('asset-monitor', 'Low'),
        };
    }
}
