<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/** Problems that belong to a file or a reference rather than to an asset. */
enum IssueType: string
{
    /** A file in a volume's storage with no asset. */
    case UNINDEXED = 'unindexed';
    /** A reference tag, asset URL or asset query naming an asset that doesn't exist. */
    case UNRESOLVED_REFERENCE = 'unresolved-reference';
    /** A volume whose storage could not be listed. */
    case STORAGE_ERROR = 'storage-error';

    public function label(): string
    {
        return match ($this) {
            self::UNINDEXED => Craft::t('asset-monitor', 'Unindexed file'),
            self::UNRESOLVED_REFERENCE => Craft::t('asset-monitor', 'Unresolved reference'),
            self::STORAGE_ERROR => Craft::t('asset-monitor', 'Storage error'),
        };
    }
}
