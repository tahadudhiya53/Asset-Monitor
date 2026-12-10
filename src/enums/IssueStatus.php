<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

enum IssueStatus: string
{
    case OPEN = 'open';
    case PROTECTED = 'protected';
    case REMOVED = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => Craft::t('asset-monitor', 'Open'),
            self::PROTECTED => Craft::t('asset-monitor', 'Kept'),
            self::REMOVED => Craft::t('asset-monitor', 'Removed'),
        };
    }
}
