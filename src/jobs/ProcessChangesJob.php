<?php

namespace Tahadudhiya\AssetMonitor\jobs;

use Craft;
use craft\helpers\Queue;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use Tahadudhiya\AssetMonitor\AssetMonitor;

/**
 * Reads the references of content saved or deleted since it was last looked at, a few hundred
 * elements per job, and classifies the assets involved again. Queued (with a short delay, so
 * many saves become one job) when a request that changed content ends; queues itself again while
 * changes remain. Only one runs at a time.
 */
class ProcessChangesJob extends BaseJob
{
    public const CACHE_KEY = 'assetmonitor:changes-job';
    private const PER_JOB = 300;

    public function execute($queue): void
    {
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire('assetmonitor:changes')) {
            return;
        }

        try {
            Craft::$app->getCache()->delete(self::CACHE_KEY);
            AssetMonitor::getInstance()->getDetection()->processChanges(self::PER_JOB);
        } finally {
            $mutex->release('assetmonitor:changes');
        }

        if (AssetMonitor::getInstance()->getDetection()->pendingChanges() > 0) {
            self::schedule(5);
        }
    }

    /** Queues the job unless one is already waiting. */
    public static function schedule(int $delay = 30): void
    {
        if (Craft::$app->getCache()->add(self::CACHE_KEY, 1, 900)) {
            Queue::push(new self(), 2048, $delay);
        }
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('asset-monitor', 'Asset Monitor: reading content changes');
    }
}
