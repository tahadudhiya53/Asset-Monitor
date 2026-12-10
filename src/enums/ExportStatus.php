<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

enum ExportStatus: string
{
    case QUEUED = 'queued';
    case READY = 'ready';
    case FAILED = 'failed';
    case EXPIRED = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::QUEUED => Craft::t('asset-monitor', 'Being prepared'),
            self::READY => Craft::t('asset-monitor', 'Ready'),
            self::FAILED => Craft::t('asset-monitor', 'Failed'),
            self::EXPIRED => Craft::t('asset-monitor', 'Expired'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::QUEUED => 'blue',
            self::READY => 'teal',
            self::FAILED => 'red',
            self::EXPIRED => 'gray',
        };
    }
}
