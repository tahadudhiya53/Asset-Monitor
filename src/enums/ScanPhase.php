<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * The steps of a scan, in the order they run. Each step walks its own source a batch per job, so a
 * scan of any size fits the queue's time limit.
 */
enum ScanPhase: string
{
    case INVENTORY = 'inventory';
    case FILES = 'files';
    case HASHES = 'hashes';
    case DETECTORS = 'detectors';
    case CLASSIFY = 'classify';
    case CRAWL = 'crawl';
    case FINISH = 'finish';

    public function label(): string
    {
        return match ($this) {
            self::INVENTORY => Craft::t('asset-monitor', 'Reading assets and checking files'),
            self::FILES => Craft::t('asset-monitor', 'Listing files in storage'),
            self::HASHES => Craft::t('asset-monitor', 'Finding duplicates'),
            self::DETECTORS => Craft::t('asset-monitor', 'Finding where assets are used'),
            self::CLASSIFY => Craft::t('asset-monitor', 'Classifying assets'),
            self::CRAWL => Craft::t('asset-monitor', 'Crawling the website'),
            self::FINISH => Craft::t('asset-monitor', 'Finishing'),
        };
    }
}
