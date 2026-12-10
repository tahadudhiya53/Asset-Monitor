<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\queue\QueueInterface;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\DetectorStatus;
use Tahadudhiya\AssetMonitor\enums\ScanPhase;
use Tahadudhiya\AssetMonitor\enums\ScanStatus;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\errors\ScanInProgressException;
use Tahadudhiya\AssetMonitor\events\ScanEvent;
use Tahadudhiya\AssetMonitor\jobs\ScanJob;
use Tahadudhiya\AssetMonitor\models\Scan;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\ScanRecord;
use yii\base\Component;
use yii\base\InvalidArgumentException;

/**
 * Starts, tracks, cancels and finishes scans: the only writer of `assetmonitor_scans`.
 *
 * One scan runs at a time, guarded by a mutex while it starts. Its state (phase, cursor, detector
 * outcomes) lives in its row, so each queue job does one bounded batch and the next picks up where
 * it stopped, in another request or after a retry. A scan whose jobs stopped reporting is treated
 * as failed once {@see STALE_AFTER} has passed with nothing left in the queue, or
 * {@see ABANDONED_AFTER} in any case.
 */
class Scans extends Component
{
    /** @event ScanEvent A scan completed, failed or was cancelled. */
    public const EVENT_AFTER_SCAN = 'afterScan';

    public const STALE_AFTER = 1800;
    public const ABANDONED_AFTER = 21600;

    /** An incremental scan of more changed assets than this runs as a full scan. */
    public const MAX_INCREMENTAL_ASSETS = 20000;

    /** Warnings kept per scan (all are counted). */
    private const MAX_WARNINGS = 200;

    private const MUTEX = 'assetmonitor:scans';

    /**
     * Queues a scan.
     *
     * @param array{volumeIds?: list<int>|null, assetIds?: list<int>|null} $scope
     * @throws ScanInProgressException when another scan is queued or running.
     * @throws InvalidArgumentException when the scope doesn't suit the type.
     */
    public function start(ScanType $type, array $scope = [], ?User $user = null): Scan
    {
        $plugin = AssetMonitor::getInstance();
        $scope = ['volumeIds' => self::ids($scope['volumeIds'] ?? null), 'assetIds' => self::ids($scope['assetIds'] ?? null)];

        if ($type === ScanType::VOLUME && empty($scope['volumeIds'])) {
            throw new InvalidArgumentException(Craft::t('asset-monitor', 'Choose at least one volume to scan.'));
        }

        if ($type === ScanType::ASSETS && empty($scope['assetIds'])) {
            throw new InvalidArgumentException(Craft::t('asset-monitor', 'Choose at least one asset to scan.'));
        }

        if ($type === ScanType::FRONTEND && !$plugin->getSettings()->frontendScanEnabled) {
            throw new InvalidArgumentException(Craft::t('asset-monitor', 'The website crawl is turned off in the settings.'));
        }

        if ($type === ScanType::CHANGES) {
            throw new InvalidArgumentException('Content changes are processed in the background, not started as a scan.');
        }

        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire(self::MUTEX, 5)) {
            throw new ScanInProgressException(Craft::t('asset-monitor', 'Another scan is starting. Try again in a moment.'));
        }

        try {
            if ($this->active() !== null) {
                throw new ScanInProgressException(Craft::t('asset-monitor', 'A scan is already running or waiting to start.'));
            }

            if ($type === ScanType::INCREMENTAL) {
                $since = $this->changedSince();

                if ($since === null) {
                    $type = ScanType::FULL;
                } else {
                    $ids = $this->incrementalAssetIds($since);

                    if (count($ids) > self::MAX_INCREMENTAL_ASSETS) {
                        $type = ScanType::FULL;
                    } else {
                        $scope = ['volumeIds' => null, 'assetIds' => $ids];
                    }
                }
            }

            if ($type === ScanType::FULL) {
                $scope = ['volumeIds' => null, 'assetIds' => null];
            }

            Db::insert(ScanRecord::TABLE, [
                'type' => $type->value,
                'status' => ScanStatus::QUEUED->value,
                'phase' => ($type === ScanType::FRONTEND ? ScanPhase::CRAWL : ScanPhase::INVENTORY)->value,
                'scope' => Json::encode($scope),
                'userId' => $user?->id,
                'detectors' => Json::encode([]),
                'dynamicReferences' => Json::encode([]),
                'warnings' => Json::encode([]),
                'cursor' => Json::encode([]),
            ]);
            $id = (int)Craft::$app->getDb()->getLastInsertID(ScanRecord::TABLE);
        } finally {
            $mutex->release(self::MUTEX);
        }

        Queue::push(new ScanJob(['scanId' => $id]), null, null, $plugin->getSettings()->jobTimeout);
        $plugin->getAuditLog()->log('scan.started', 'success', Craft::t('asset-monitor', '{type} queued.', ['type' => $type->label()]), ['scope' => array_map(static fn(?array $ids): ?int => $ids === null ? null : count($ids), $scope)], scanId: $id, user: $user);

        return $this->get($id) ?? throw new \LogicException('A scan just saved could not be read.');
    }

    /**
     * Assets an incremental scan reads: changed in Craft since the last scan began, or marked stale
     * by content changes since.
     *
     * @return list<int>
     */
    private function incrementalAssetIds(string $since): array
    {
        $inventory = AssetMonitor::getInstance()->getInventory();
        $changed = array_map('intval', $inventory->assetQuery(null, null, $since)->select(['assets.id'])->limit(self::MAX_INCREMENTAL_ASSETS + 1)->column());
        $stale = array_map('intval', (new Query())->select(['assetId'])->from(AssetRecord::TABLE)->where(['stale' => true])->limit(self::MAX_INCREMENTAL_ASSETS + 1)->column());
        // Assets never classified (uploaded since, or skipped by a failed scan).
        $unscanned = array_map('intval', $inventory->assetQuery()->select(['assets.id'])
            ->leftJoin(['am' => AssetRecord::TABLE], '[[am.assetId]] = [[assets.id]]')
            ->andWhere(['or', ['am.assetId' => null], ['am.dateScanned' => null]])
            ->limit(self::MAX_INCREMENTAL_ASSETS + 1)
            ->column());

        return array_values(array_unique(array_merge($changed, $stale, $unscanned)));
    }

    /**
     * @return list<int>|null
     */
    private static function ids(mixed $value): ?array
    {
        if ($value === null || $value === []) {
            return null;
        }

        return array_values(array_unique(array_filter(array_map('intval', (array)$value), static fn(int $id): bool => $id > 0)));
    }

    public function get(int $id): ?Scan
    {
        $row = (new Query())->from(ScanRecord::TABLE)->where(['id' => $id])->one();

        return $row ? Scan::fromRow($row) : null;
    }

    public function latest(): ?Scan
    {
        $row = (new Query())->from(ScanRecord::TABLE)->orderBy(['id' => SORT_DESC])->one();

        return $row ? Scan::fromRow($row) : null;
    }

    /**
     * @param list<ScanType> $types
     */
    public function latestCompleted(array $types = [ScanType::FULL]): ?Scan
    {
        $row = (new Query())
            ->from(ScanRecord::TABLE)
            ->where(['status' => ScanStatus::COMPLETED->value, 'type' => array_map(static fn(ScanType $type): string => $type->value, $types)])
            ->orderBy(['completedAt' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        return $row ? Scan::fromRow($row) : null;
    }

    /** The queued or running scan, if any; one that stopped responding is failed instead. */
    public function active(): ?Scan
    {
        $row = (new Query())
            ->from(ScanRecord::TABLE)
            ->where(['status' => [ScanStatus::QUEUED->value, ScanStatus::RUNNING->value]])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        if (!$row) {
            return null;
        }

        $scan = Scan::fromRow($row);
        $idle = time() - $scan->dateUpdated->getTimestamp();

        if ($idle > self::ABANDONED_AFTER || ($idle > self::STALE_AFTER && !self::queueIsBusy())) {
            $this->fail($scan->id, Craft::t('asset-monitor', 'The scan stopped responding and was stopped.'));

            return null;
        }

        return $scan;
    }

    private static function queueIsBusy(): bool
    {
        $queue = Craft::$app->getQueue();

        return $queue instanceof QueueInterface && ($queue->getHasWaitingJobs() || $queue->getHasReservedJobs());
    }

    /** Whether a job of this scan may carry on. */
    public function mayContinue(Scan $scan): bool
    {
        return $scan->status->isActive();
    }

    /**
     * When an incremental scan starts reading from: the start of the last completed full,
     * incremental or volume scan, with its offset (element queries read a date without one in the
     * app's timezone).
     */
    public function changedSince(): ?string
    {
        $scan = $this->latestCompleted([ScanType::FULL, ScanType::INCREMENTAL]);

        return $scan?->startedAt !== null ? Db::prepareDateForDb($scan->startedAt) : null;
    }

    public function markRunning(int $id): void
    {
        Db::update(ScanRecord::TABLE, [
            'status' => ScanStatus::RUNNING->value,
            'startedAt' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $id, 'status' => ScanStatus::QUEUED->value]);
    }

    /**
     * Saves where a scan has got to.
     *
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $extra Other columns (totalItems, processedItems…).
     */
    public function save(int $id, ScanPhase $phase, array $cursor, array $extra = []): void
    {
        Db::update(ScanRecord::TABLE, ['phase' => $phase->value, 'cursor' => Json::encode($cursor), 'attempts' => 0] + $extra, ['id' => $id]);
    }

    public function setDetector(int $id, string $handle, DetectorStatus $status): void
    {
        $scan = $this->get($id);

        if ($scan === null) {
            return;
        }

        $detectors = $scan->detectors;
        $detectors[$handle] = $status->value;
        Db::update(ScanRecord::TABLE, ['detectors' => Json::encode($detectors)], ['id' => $id]);
    }

    /**
     * @param array<string, string> $dynamic
     */
    public function addDynamicReferences(int $id, array $dynamic): void
    {
        if ($dynamic === []) {
            return;
        }

        $scan = $this->get($id);

        if ($scan !== null) {
            Db::update(ScanRecord::TABLE, ['dynamicReferences' => Json::encode($scan->dynamicReferences + $dynamic)], ['id' => $id]);
        }
    }

    public function setFingerprint(int $id, string $fingerprint): void
    {
        Db::update(ScanRecord::TABLE, ['sourceFingerprint' => $fingerprint], ['id' => $id]);
    }

    /**
     * @param list<string> $warnings
     */
    public function addWarnings(int $id, array $warnings, bool $errors = false): void
    {
        if ($warnings === []) {
            return;
        }

        $scan = $this->get($id);

        if ($scan === null) {
            return;
        }

        $kept = array_slice(array_merge($scan->warnings, array_map(static fn(string $w): string => mb_substr($w, 0, 500), $warnings)), 0, self::MAX_WARNINGS);
        Db::update(ScanRecord::TABLE, [
            'warnings' => Json::encode($kept),
            'warningCount' => $scan->warningCount + count($warnings),
            'errorCount' => $scan->errorCount + ($errors ? count($warnings) : 0),
        ], ['id' => $id]);
    }

    /** Counts a failed attempt; returns how many there have been. */
    public function recordAttempt(int $id, string $error): int
    {
        $scan = $this->get($id);
        $attempts = ($scan->attempts ?? 0) + 1;
        Db::update(ScanRecord::TABLE, ['attempts' => $attempts, 'error' => mb_substr($error, 0, 1000), 'errorCount' => ($scan->errorCount ?? 0) + 1], ['id' => $id]);

        return $attempts;
    }

    /**
     * @param array<string, mixed> $summary
     */
    public function complete(int $id, array $summary): void
    {
        $scan = $this->get($id);
        $now = new DateTime();

        Db::update(ScanRecord::TABLE, [
            'status' => ScanStatus::COMPLETED->value,
            'phase' => ScanPhase::FINISH->value,
            'summary' => Json::encode($summary),
            'error' => null,
            'completedAt' => Db::prepareDateForDb($now),
            'durationSeconds' => $scan?->startedAt !== null ? max(0, $now->getTimestamp() - $scan->startedAt->getTimestamp()) : null,
        ], ['id' => $id]);

        $this->finished($id, 'scan.completed', 'success', Craft::t('asset-monitor', '{type} completed.', ['type' => $scan?->type->label() ?? '']));
    }

    public function fail(int $id, string $message): void
    {
        $this->stop($id, ScanStatus::FAILED, $message);
        $this->finished($id, 'scan.failed', 'failed', $message);
    }

    /**
     * Cancels a queued or running scan. Its jobs stop at their next batch; assets it had started on
     * are marked stale, so none is cleaned up on a half-finished result.
     */
    public function cancel(int $id, ?User $user): bool
    {
        $scan = $this->get($id);

        if ($scan === null || !$scan->status->isActive()) {
            return false;
        }

        $this->stop($id, ScanStatus::CANCELLED, Craft::t('asset-monitor', 'Cancelled.'), true);
        $this->finished($id, 'scan.cancelled', 'cancelled', Craft::t('asset-monitor', '{type} cancelled.', ['type' => $scan->type->label()]), $user);

        return true;
    }

    private function stop(int $id, ScanStatus $status, string $message, bool $cancel = false): void
    {
        $scan = $this->get($id);
        $now = new DateTime();

        Db::update(ScanRecord::TABLE, [
            'status' => $status->value,
            'error' => mb_substr($message, 0, 1000),
            'cancelRequested' => $cancel,
            'completedAt' => Db::prepareDateForDb($now),
            'durationSeconds' => $scan?->startedAt !== null ? max(0, $now->getTimestamp() - $scan->startedAt->getTimestamp()) : null,
        ], ['id' => $id]);

        Db::update(AssetRecord::TABLE, ['stale' => true, 'staleSince' => Db::prepareDateForDb($now)], ['scanId' => $id], [], false);
    }

    private function finished(int $id, string $action, string $status, string $message, ?User $user = null): void
    {
        $plugin = AssetMonitor::getInstance();
        $scan = $this->get($id);

        if ($scan === null) {
            return;
        }

        $plugin->getAuditLog()->log($action, $status, $message, ['type' => $scan->type->value, 'warnings' => $scan->warningCount, 'errors' => $scan->errorCount, 'duration' => $scan->durationSeconds], scanId: $id, user: $user);

        try {
            $plugin->getReports()->scanFinished($scan);
        } catch (\Throwable $exception) {
            Craft::error('Asset Monitor could not send the scan notification: ' . $exception->getMessage(), __METHOD__);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_SCAN)) {
            $this->trigger(self::EVENT_AFTER_SCAN, new ScanEvent(['scan' => $scan]));
        }
    }

    /**
     * Scans for the history page.
     *
     * @param array{type?: string|null, status?: string|null, from?: DateTime|null, to?: DateTime|null} $filters
     */
    public function historyQuery(array $filters = []): Query
    {
        $query = (new Query())->from(ScanRecord::TABLE);

        if (!empty($filters['type'])) {
            $query->andWhere(['type' => $filters['type']]);
        }

        if (!empty($filters['status'])) {
            $query->andWhere(['status' => $filters['status']]);
        }

        if (!empty($filters['from'])) {
            $query->andWhere(['>=', 'dateCreated', Db::prepareDateForDb($filters['from'])]);
        }

        if (!empty($filters['to'])) {
            $query->andWhere(['<', 'dateCreated', Db::prepareDateForDb($filters['to'])]);
        }

        return $query;
    }

    /** When a scan last completed for the whole library. */
    public function lastFullScanDate(): ?DateTime
    {
        $value = (new Query())->select(['completedAt'])->from(ScanRecord::TABLE)->where(['status' => ScanStatus::COMPLETED->value, 'type' => ScanType::FULL->value])->max('completedAt');

        return $value ? DateTimeHelper::toDateTime($value) ?: null : null;
    }
}
