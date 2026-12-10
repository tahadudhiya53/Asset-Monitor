<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

enum OperationType: string
{
    case CLEANUP = 'cleanup';
    case RESTORE = 'restore';
    case PURGE = 'purge';
    case CONSOLIDATE = 'consolidate';
    case UNINDEXED_CLEANUP = 'unindexed-cleanup';

    public function label(): string
    {
        return match ($this) {
            self::CLEANUP => Craft::t('asset-monitor', 'Move to recycle bin'),
            self::RESTORE => Craft::t('asset-monitor', 'Restore'),
            self::PURGE => Craft::t('asset-monitor', 'Permanent deletion'),
            self::CONSOLIDATE => Craft::t('asset-monitor', 'Duplicate consolidation'),
            self::UNINDEXED_CLEANUP => Craft::t('asset-monitor', 'Unindexed file cleanup'),
        };
    }
}
