<?php

namespace Tahadudhiya\AssetMonitor\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use Tahadudhiya\AssetMonitor\AssetMonitor;

/** Refreshes every asset's cached protection flag after a rule changed (large libraries). */
class RefreshProtectionJob extends BaseJob
{
    public function execute($queue): void
    {
        AssetMonitor::getInstance()->getProtection()->refreshFlags();
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('asset-monitor', 'Asset Monitor: applying protection rules');
    }
}
