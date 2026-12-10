<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/** What happened to one item of a bulk operation. Every item gets one: nothing is skipped silently. */
enum ItemResult: string
{
    case SUCCESS = 'success';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';
    case ELIGIBLE = 'eligible';
    case BLOCKED = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::SUCCESS => Craft::t('asset-monitor', 'Done'),
            self::FAILED => Craft::t('asset-monitor', 'Failed'),
            self::SKIPPED => Craft::t('asset-monitor', 'Skipped'),
            self::ELIGIBLE => Craft::t('asset-monitor', 'Eligible'),
            self::BLOCKED => Craft::t('asset-monitor', 'Blocked'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::SUCCESS, self::ELIGIBLE => 'teal',
            self::FAILED => 'red',
            self::SKIPPED, self::BLOCKED => 'orange',
        };
    }
}
