<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * Where an asset moved to the recycle bin stands. {@see PENDING} and {@see RESTORING} are
 * in-between states: one left behind by an interrupted request is found and finished, or undone,
 * by {@see \Tahadudhiya\AssetMonitor\services\RecycleBin::recover()}.
 */
enum RecycleStatus: string
{
    case PENDING = 'pending';
    case QUARANTINED = 'quarantined';
    case RESTORING = 'restoring';
    case RESTORED = 'restored';
    case PURGED = 'purged';
    case FAILED = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => Craft::t('asset-monitor', 'Being moved'),
            self::QUARANTINED => Craft::t('asset-monitor', 'In the recycle bin'),
            self::RESTORING => Craft::t('asset-monitor', 'Being restored'),
            self::RESTORED => Craft::t('asset-monitor', 'Restored'),
            self::PURGED => Craft::t('asset-monitor', 'Permanently deleted'),
            self::FAILED => Craft::t('asset-monitor', 'Failed'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::QUARANTINED => 'orange',
            self::RESTORED => 'teal',
            self::PURGED => 'gray',
            self::FAILED => 'red',
            default => 'blue',
        };
    }
}
