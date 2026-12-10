<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

enum OperationStatus: string
{
    /** A dry run, waiting for confirmation. */
    case PREVIEW = 'preview';
    case RUNNING = 'running';
    case COMPLETED = 'completed';
    /** Some items succeeded and some failed or were skipped. */
    case PARTIAL = 'partial';
    case FAILED = 'failed';
    /** A dry run that was never confirmed in time, or was replaced. */
    case EXPIRED = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::PREVIEW => Craft::t('asset-monitor', 'Dry run'),
            self::RUNNING => Craft::t('asset-monitor', 'Running'),
            self::COMPLETED => Craft::t('asset-monitor', 'Completed'),
            self::PARTIAL => Craft::t('asset-monitor', 'Partly completed'),
            self::FAILED => Craft::t('asset-monitor', 'Failed'),
            self::EXPIRED => Craft::t('asset-monitor', 'Expired'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::PREVIEW, self::RUNNING => 'blue',
            self::COMPLETED => 'teal',
            self::PARTIAL => 'orange',
            self::FAILED => 'red',
            self::EXPIRED => 'gray',
        };
    }
}
