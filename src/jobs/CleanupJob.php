<?php

namespace Tahadudhiya\AssetMonitor\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use Tahadudhiya\AssetMonitor\AssetMonitor;

/**
 * Runs a confirmed cleanup. Each asset is checked again and locked before it is moved; items
 * already done are skipped if the job runs twice.
 */
class CleanupJob extends BaseJob
{
    public int $operationId = 0;

    public function execute($queue): void
    {
        AssetMonitor::getInstance()->getCleanup()->run($this->operationId);
    }

    public function getTtr(): int
    {
        return 3600;
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('asset-monitor', 'Asset Monitor: moving assets to the recycle bin');
    }
}
