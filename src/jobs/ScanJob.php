<?php

namespace Tahadudhiya\AssetMonitor\jobs;

use Craft;
use craft\helpers\Db;
use craft\helpers\Queue as QueueHelper;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\DetectorStatus;
use Tahadudhiya\AssetMonitor\enums\ScanPhase;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\models\Scan;
use Tahadudhiya\AssetMonitor\models\ScanContext;
use yii\queue\RetryableJobInterface;

/**
 * One batch of a scan. The scan's phase and cursor are read from its row and saved back after the
 * batch, then the next job is queued: no job outlasts the queue's time limit, nothing is held in
 * memory between batches, and a failed job retried by the queue resumes where it stopped.
 *
 * A batch that keeps failing is retried up to the configured limit. After that a usage detector
 * is marked failed and the scan carries on (its assets become uncertain, never unused); a failed
 * storage listing or hashing step is reported and skipped; a failure anywhere else fails the scan.
 */
class ScanJob extends BaseJob implements RetryableJobInterface
{
    public int $scanId = 0;

    public function execute($queue): void
    {
        $plugin = AssetMonitor::getInstance();
        $scans = $plugin->getScans();
        $scan = $scans->get($this->scanId);

        if ($scan === null || !$scans->mayContinue($scan)) {
            return;
        }

        $mutex = Craft::$app->getMutex();
        $lock = "assetmonitor:scan:$this->scanId";

        if (!$mutex->acquire($lock)) {
            return;
        }

        $next = false;

        try {
            $scans->markRunning($scan->id);
            $scan = $scans->get($scan->id) ?? $scan;
            $next = $this->step($scan);
            $total = (int)($scan->cursor['phaseTotal'] ?? 0);
            $this->setProgress($queue, $total > 0 ? min(1, (int)($scan->cursor['phaseDone'] ?? 0) / $total) : 0, $scan->phase?->label());
        } catch (\Throwable $exception) {
            $message = sprintf('%s: %s', $scan->phase->value ?? 'scan', $exception->getMessage());
            Craft::error(sprintf('Asset Monitor scan %d failed (%s)', $this->scanId, $message), __METHOD__);
            Craft::$app->getErrorHandler()->logException($exception);
            $attempts = $scans->recordAttempt($scan->id, $message);

            if ($attempts < $plugin->getSettings()->retryLimit) {
                // Retried by the queue; the cursor wasn't moved, so the batch runs again.
                throw $exception;
            }

            $next = $this->giveUp($scan, $exception);
        } finally {
            $mutex->release($lock);
        }

        // Queued only once the lock is released, so a second worker never finds it held.
        if ($next) {
            QueueHelper::push(new self(['scanId' => $this->scanId]), null, null, $plugin->getSettings()->jobTimeout);
        }
    }

    /**
     * Runs one batch of the current phase. Returns whether another job is needed.
     */
    private function step(Scan $scan): bool
    {
        return match ($scan->phase) {
            ScanPhase::INVENTORY, null => $this->inventory($scan),
            ScanPhase::FILES => $this->files($scan),
            ScanPhase::HASHES => $this->hashes($scan),
            ScanPhase::DETECTORS => $this->detectors($scan),
            ScanPhase::CRAWL => $this->crawl($scan),
            ScanPhase::CLASSIFY => $this->classify($scan),
            ScanPhase::FINISH => $this->finish($scan),
        };
    }

    private function inventory(Scan $scan): bool
    {
        $plugin = AssetMonitor::getInstance();
        $inventory = $plugin->getInventory();
        $cursor = $scan->cursor;
        [$volumeIds, $assetIds] = self::scope($scan);

        if (!isset($cursor['phaseTotal'])) {
            $total = (int)$inventory->assetQuery($volumeIds, $assetIds)->count();
            $cursor = ['after' => 0, 'phaseTotal' => $total, 'phaseDone' => 0];
            $plugin->getScans()->save($scan->id, ScanPhase::INVENTORY, $cursor, ['totalItems' => $total, 'processedItems' => 0]);
        }

        [$last, $count] = $inventory->scanBatch($volumeIds, $assetIds, (int)$cursor['after'], $plugin->getSettings()->scanBatchSize, null, $scan->id);
        $done = (int)$cursor['phaseDone'] + $count;

        if ($last !== null) {
            $plugin->getScans()->save($scan->id, ScanPhase::INVENTORY, ['after' => $last] + ['phaseTotal' => $cursor['phaseTotal'], 'phaseDone' => $done], ['processedItems' => $done]);

            return true;
        }

        $plugin->getScans()->save($scan->id, $this->after(ScanPhase::INVENTORY, $scan), [], ['processedItems' => $done]);

        return true;
    }

    private function files(Scan $scan): bool
    {
        $plugin = AssetMonitor::getInstance();
        [$volumeIds] = self::scope($scan);
        $volumes = $volumeIds ?? $plugin->getInventory()->scannedVolumeIds();
        $cursor = $scan->cursor;
        $state = $cursor['storage'] ?? null;
        $result = $plugin->getStorageScanner()->batch($volumes, $state, $scan->id);
        $plugin->getScans()->addWarnings($scan->id, $result['warnings']);
        $summary = [
            'phaseTotal' => 0,
            'phaseDone' => (int)($cursor['phaseDone'] ?? 0) + $result['processed'],
            'transformBytes' => (int)($cursor['transformBytes'] ?? 0) + $result['transformBytes'],
            'unindexed' => (int)($cursor['unindexed'] ?? 0) + $result['unindexed'],
        ];

        if ($result['cursor'] !== null) {
            $plugin->getScans()->save($scan->id, ScanPhase::FILES, ['storage' => $result['cursor']] + $summary);

            return true;
        }

        $plugin->getStorageScanner()->pruneNotSeenSince(Db::prepareDateForDb($scan->startedAt ?? new \DateTime()), $volumes);
        $plugin->getScans()->save($scan->id, $this->after(ScanPhase::FILES, $scan), ['carry' => ['transformBytes' => $summary['transformBytes'], 'unindexed' => $summary['unindexed']]]);

        return true;
    }

    private function hashes(Scan $scan): bool
    {
        $plugin = AssetMonitor::getInstance();
        $hashes = $plugin->getHashes();
        [$volumeIds, $assetIds] = self::scope($scan);
        $cursor = $scan->cursor;

        if (!isset($cursor['phaseTotal'])) {
            $cursor = ['after' => 0, 'phaseTotal' => (int)$hashes->candidatesQuery($volumeIds, $assetIds)->count(), 'phaseDone' => 0, 'carry' => $cursor['carry'] ?? []];
        }

        [$last, $count, $warnings] = $hashes->batch($volumeIds, $assetIds, (int)$cursor['after'], $plugin->getSettings()->hashBatchSize);
        $plugin->getScans()->addWarnings($scan->id, $warnings);
        $cursor['phaseDone'] += $count;

        if ($last !== null) {
            $plugin->getScans()->save($scan->id, ScanPhase::HASHES, ['after' => $last] + $cursor);

            return true;
        }

        $hashes->refreshFlags();
        $plugin->getScans()->save($scan->id, $this->after(ScanPhase::HASHES, $scan), ['carry' => $cursor['carry'] ?? []]);

        return true;
    }

    private function detectors(Scan $scan): bool
    {
        $plugin = AssetMonitor::getInstance();
        $detection = $plugin->getDetection();
        $scans = $plugin->getScans();
        $cursor = $scan->cursor;

        // First batch: every detector starts pending, or disabled.
        if (!isset($cursor['handles'])) {
            $handles = [];

            foreach ($detection->all() as $handle => $detector) {
                if ($detector->isEnabled()) {
                    $handles[] = $handle;
                    $scans->setDetector($scan->id, $handle, DetectorStatus::PENDING);
                } else {
                    $scans->setDetector($scan->id, $handle, DetectorStatus::DISABLED);
                }
            }

            $cursor = ['handles' => $handles, 'index' => 0, 'detector' => null, 'phaseTotal' => null, 'phaseDone' => 0, 'carry' => $cursor['carry'] ?? []];
        }

        $handle = $cursor['handles'][$cursor['index']] ?? null;

        if ($handle === null) {
            $scans->save($scan->id, $this->after(ScanPhase::DETECTORS, $scan), ['carry' => $cursor['carry'] ?? []]);

            return true;
        }

        $detector = $detection->get($handle);

        if ($detector === null) {
            $scans->setDetector($scan->id, $handle, DetectorStatus::FAILED);
            $scans->addWarnings($scan->id, [Craft::t('asset-monitor', 'The {detector} detector is no longer available.', ['detector' => $handle])], true);

            return $this->nextDetector($scan, $cursor);
        }

        $context = $this->context($scan);

        if ($cursor['phaseTotal'] === null) {
            $cursor['phaseTotal'] = $detector->count($context);
        }

        $settings = $plugin->getSettings();
        $limit = $handle === 'templates' ? $settings->sourceBatchSize : $settings->contentBatchSize;
        $batch = $detector->detect($context, $cursor['detector'], $limit);
        $scans->addWarnings($scan->id, $batch->warnings);
        $scans->addDynamicReferences($scan->id, $batch->dynamicReferences);
        $cursor['phaseDone'] += $batch->processed;

        if (!$batch->isDone()) {
            $cursor['detector'] = $batch->cursor;
            $scans->save($scan->id, ScanPhase::DETECTORS, $cursor);

            return true;
        }

        if ($batch->fingerprint !== null) {
            $scans->setFingerprint($scan->id, $batch->fingerprint);
        }

        // Evidence this detector didn't find again is gone.
        $plugin->getUsages()->prune($handle, Db::prepareDateForDb($scan->startedAt ?? new \DateTime()), $context->scope());
        $scans->setDetector($scan->id, $handle, DetectorStatus::COMPLETED);

        return $this->nextDetector($scan, $cursor);
    }

    /**
     * @param array<string, mixed> $cursor
     */
    private function nextDetector(Scan $scan, array $cursor): bool
    {
        $cursor['index']++;
        $cursor['detector'] = null;
        $cursor['phaseTotal'] = null;
        $cursor['phaseDone'] = 0;
        AssetMonitor::getInstance()->getScans()->save($scan->id, ScanPhase::DETECTORS, $cursor);

        return true;
    }

    private function crawl(Scan $scan): bool
    {
        $plugin = AssetMonitor::getInstance();
        $result = $plugin->getCrawler()->batch($scan);
        $plugin->getScans()->addWarnings($scan->id, $result['warnings']);

        if (!$result['done']) {
            $plugin->getScans()->save($scan->id, ScanPhase::CRAWL, ['phaseTotal' => $result['total'], 'phaseDone' => $result['fetched']]);

            return true;
        }

        $plugin->getCrawler()->finish($scan);
        $plugin->getScans()->setDetector($scan->id, 'frontend', $result['failed'] ? DetectorStatus::FAILED : DetectorStatus::COMPLETED);
        $plugin->getScans()->save($scan->id, ScanPhase::CLASSIFY, ['carry' => ['pages' => $result['fetched']]]);

        return true;
    }

    private function classify(Scan $scan): bool
    {
        $plugin = AssetMonitor::getInstance();
        $classification = $plugin->getClassification();
        $cursor = $scan->cursor;

        // The crawl only changes what it found or lost: those assets were marked stale.
        if ($scan->type === ScanType::FRONTEND) {
            $count = $classification->classifyStale($plugin->getSettings()->scanBatchSize);
            $plugin->getScans()->save($scan->id, $count > 0 ? ScanPhase::CLASSIFY : ScanPhase::FINISH, $cursor);

            return true;
        }

        [$volumeIds, $assetIds] = self::scope($scan);
        $classification->reset();
        $startedAt = Db::prepareDateForDb($scan->startedAt ?? new \DateTime());
        [$last, $count] = $classification->batch($scan->id, $volumeIds, $assetIds, (int)($cursor['after'] ?? 0), $plugin->getSettings()->scanBatchSize, $startedAt);
        $cursor['phaseTotal'] ??= $scan->processedItems;
        $cursor['phaseDone'] = (int)($cursor['phaseDone'] ?? 0) + $count;

        if ($last !== null) {
            $plugin->getScans()->save($scan->id, ScanPhase::CLASSIFY, ['after' => $last] + $cursor);

            return true;
        }

        $plugin->getScans()->save($scan->id, ScanPhase::FINISH, ['carry' => $cursor['carry'] ?? []]);

        return true;
    }

    private function finish(Scan $scan): bool
    {
        $plugin = AssetMonitor::getInstance();
        [$volumeIds, $assetIds] = self::scope($scan);
        $since = Db::prepareDateForDb($scan->startedAt ?? new \DateTime());
        $carry = $scan->cursor['carry'] ?? [];

        if ($scan->type === ScanType::FULL || $scan->type === ScanType::VOLUME) {
            $plugin->getInventory()->pruneNotScannedSince($since, $volumeIds);
        }

        if ($scan->isWholeLibrary() && $scan->detectorsComplete()) {
            $plugin->getIssues()->pruneUnresolvedSince($since);
        }

        $plugin->getInventory()->pruneTrashed();
        $snapshot = null;

        if ($scan->type === ScanType::FULL) {
            $snapshot = $plugin->getStorage()->takeSnapshot($carry['transformBytes'] ?? null);
        }

        $stats = $plugin->getStorage()->totals(null);
        $plugin->getScans()->complete($scan->id, [
            'assets' => $scan->processedItems,
            'scope' => $assetIds !== null ? count($assetIds) . ' assets' : ($volumeIds !== null ? count($volumeIds) . ' volumes' : 'all'),
            'used' => $stats['counts']['used'] ?? 0,
            'unused' => $stats['counts']['unused'] ?? 0,
            'uncertain' => $stats['counts']['uncertain'] ?? 0,
            'draft' => $stats['counts']['draft'] ?? 0,
            'revision' => $stats['counts']['revision'] ?? 0,
            'potentialSavings' => $stats['potentialSavings'] ?? 0,
            'unindexed' => $carry['unindexed'] ?? null,
            'transformBytes' => $carry['transformBytes'] ?? null,
            'pages' => $carry['pages'] ?? null,
            'snapshotId' => $snapshot,
        ]);

        try {
            $plugin->getReports()->checkStorageThreshold();
        } catch (\Throwable $exception) {
            Craft::error('Asset Monitor could not check the storage threshold: ' . $exception->getMessage(), __METHOD__);
        }

        return false;
    }

    /**
     * Gives up on a batch that kept failing: a detector, storage listing or hashing step is marked
     * failed and skipped; anything else fails the scan.
     */
    private function giveUp(Scan $scan, \Throwable $exception): bool
    {
        $plugin = AssetMonitor::getInstance();
        $scans = $plugin->getScans();
        $message = mb_substr($exception->getMessage(), 0, 300);

        switch ($scan->phase) {
            case ScanPhase::DETECTORS:
                $handle = $scan->cursor['handles'][$scan->cursor['index'] ?? 0] ?? null;

                if ($handle !== null) {
                    $scans->setDetector($scan->id, $handle, DetectorStatus::FAILED);
                    $scans->addWarnings($scan->id, [Craft::t('asset-monitor', 'The {detector} check failed: {error}. Assets it covers are uncertain.', ['detector' => $plugin->getDetection()->get($handle)?->displayName() ?? $handle, 'error' => $message])], true);

                    return $this->nextDetector($scan, $scan->cursor);
                }
                break;
            case ScanPhase::FILES:
            case ScanPhase::HASHES:
                $scans->addWarnings($scan->id, [Craft::t('asset-monitor', '{phase} stopped: {error}', ['phase' => $scan->phase->label(), 'error' => $message])], true);
                $scans->save($scan->id, $this->after($scan->phase, $scan), ['carry' => $scan->cursor['carry'] ?? []]);

                return true;
            case ScanPhase::CRAWL:
                $scans->setDetector($scan->id, 'frontend', DetectorStatus::FAILED);
                $scans->addWarnings($scan->id, [Craft::t('asset-monitor', 'The website crawl stopped: {error}', ['error' => $message])], true);
                $scans->save($scan->id, ScanPhase::CLASSIFY, []);

                return true;
            default:
                break;
        }

        $scans->fail($scan->id, Craft::t('asset-monitor', 'The scan stopped because of an error: {error}', ['error' => $message]));

        return false;
    }

    /** The phase after $phase for this scan's type and the settings. */
    private function after(ScanPhase $phase, Scan $scan): ScanPhase
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $phases = [ScanPhase::INVENTORY];

        if ($settings->findUnindexedFiles && ($scan->type === ScanType::FULL || $scan->type === ScanType::VOLUME)) {
            $phases[] = ScanPhase::FILES;
        }

        if ($settings->hashDuplicates) {
            $phases[] = ScanPhase::HASHES;
        }

        array_push($phases, ScanPhase::DETECTORS, ScanPhase::CLASSIFY, ScanPhase::FINISH);
        $index = array_search($phase, $phases, true);

        return $phases[$index === false ? count($phases) - 1 : $index + 1] ?? ScanPhase::FINISH;
    }

    /**
     * @return array{0: list<int>|null, 1: list<int>|null}
     */
    private static function scope(Scan $scan): array
    {
        $volumeIds = $scan->scope['volumeIds'] ?? null;
        $assetIds = $scan->scope['assetIds'] ?? null;

        return [is_array($volumeIds) ? array_map('intval', $volumeIds) : null, is_array($assetIds) ? array_map('intval', $assetIds) : null];
    }

    private function context(Scan $scan): ScanContext
    {
        [$volumeIds, $assetIds] = self::scope($scan);
        $plugin = AssetMonitor::getInstance();

        // Volumes not scanned at all are outside every scope.
        $volumeIds ??= $assetIds === null ? $plugin->getInventory()->scannedVolumeIds() : null;

        return new ScanContext($scan->id, Db::prepareDateForDb($scan->startedAt ?? new \DateTime()), $volumeIds, $assetIds, $plugin->getAssetLookup()->resolver());
    }

    public function getTtr(): int
    {
        return AssetMonitor::getInstance()->getSettings()->jobTimeout;
    }

    public function canRetry($attempt, $error): bool
    {
        return $attempt < AssetMonitor::getInstance()->getSettings()->retryLimit;
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('asset-monitor', 'Asset Monitor scan');
    }
}
