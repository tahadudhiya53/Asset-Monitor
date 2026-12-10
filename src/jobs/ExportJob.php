<?php

namespace Tahadudhiya\AssetMonitor\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use Tahadudhiya\AssetMonitor\AssetMonitor;

/** Prepares a large CSV or a ZIP export in the background. */
class ExportJob extends BaseJob
{
    public int $exportId = 0;

    public function execute($queue): void
    {
        AssetMonitor::getInstance()->getExports()->prepare($this->exportId);
    }

    public function getTtr(): int
    {
        return 3600;
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('asset-monitor', 'Asset Monitor: preparing an export');
    }
}
