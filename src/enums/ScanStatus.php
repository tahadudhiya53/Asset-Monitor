<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

enum ScanStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::QUEUED => Craft::t('asset-monitor', 'Queued'),
            self::RUNNING => Craft::t('asset-monitor', 'Running'),
            self::COMPLETED => Craft::t('asset-monitor', 'Completed'),
            self::FAILED => Craft::t('asset-monitor', 'Failed'),
            self::CANCELLED => Craft::t('asset-monitor', 'Cancelled'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::QUEUED, self::RUNNING => 'blue',
            self::COMPLETED => 'teal',
            self::FAILED => 'red',
            self::CANCELLED => 'gray',
        };
    }

    public function isActive(): bool
    {
        return $this === self::QUEUED || $this === self::RUNNING;
    }
}
