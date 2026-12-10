<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

enum ScanType: string
{
    /** Every asset, every check. */
    case FULL = 'full';
    /** Assets changed since the last completed scan; usage detection runs in full. */
    case INCREMENTAL = 'incremental';
    /** Every asset of some volumes. */
    case VOLUME = 'volume';
    /** Some assets, chosen by ID. */
    case ASSETS = 'assets';
    /** Content saved or deleted since it was last looked at (Craft events), in the background. */
    case CHANGES = 'changes';
    /** The optional website crawl. */
    case FRONTEND = 'frontend';

    public function label(): string
    {
        return match ($this) {
            self::FULL => Craft::t('asset-monitor', 'Full scan'),
            self::INCREMENTAL => Craft::t('asset-monitor', 'Incremental scan'),
            self::VOLUME => Craft::t('asset-monitor', 'Volume scan'),
            self::ASSETS => Craft::t('asset-monitor', 'Selected assets scan'),
            self::CHANGES => Craft::t('asset-monitor', 'Content changes scan'),
            self::FRONTEND => Craft::t('asset-monitor', 'Website crawl'),
        };
    }

    /** Whether this kind of scan reads every asset in scope, so it can complete coverage. */
    public function isComplete(): bool
    {
        return $this === self::FULL || $this === self::VOLUME;
    }
}
