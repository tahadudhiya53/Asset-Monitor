<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/** How one usage detector's part of a scan ended. */
enum DetectorStatus: string
{
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case DISABLED = 'disabled';
    case PENDING = 'pending';

    public function label(): string
    {
        return match ($this) {
            self::COMPLETED => Craft::t('asset-monitor', 'Completed'),
            self::FAILED => Craft::t('asset-monitor', 'Failed'),
            self::DISABLED => Craft::t('asset-monitor', 'Turned off'),
            self::PENDING => Craft::t('asset-monitor', 'Not run'),
        };
    }
}
