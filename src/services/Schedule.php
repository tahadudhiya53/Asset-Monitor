<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use DateTimeInterface;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\errors\ScanInProgressException;
use Tahadudhiya\AssetMonitor\records\ScanRecord;
use yii\base\Component;

/**
 * What runs on a schedule. Craft has no scheduler of its own, so `php craft asset-monitor/schedule/run`
 * is run by cron (hourly is enough); each run decides what is due: a scheduled scan inside the
 * configured hours, the summary report, expired exports, old log entries, interrupted operations,
 * and (only when turned on) purging the recycle bin past its retention.
 */
class Schedule extends Component
{
    /**
     * Whether a scheduled scan is due: the schedule allows one, the hour is inside the window
     * (which may run past midnight), and none started within the interval.
     */
    public static function isDue(string $schedule, int $windowStart, int $windowEnd, ?DateTimeInterface $lastStart, DateTimeInterface $now): bool
    {
        $interval = match ($schedule) {
            'daily' => 20 * 3600,
            'weekly' => 6 * 86400 + 12 * 3600,
            'monthly' => 27 * 86400,
            default => null,
        };

        if ($interval === null) {
            return false;
        }

        $hour = (int)$now->format('G');
        $inWindow = $windowStart < $windowEnd ? ($hour >= $windowStart && $hour < $windowEnd) : ($hour >= $windowStart || $hour < $windowEnd);

        return $inWindow && ($lastStart === null || $now->getTimestamp() - $lastStart->getTimestamp() >= $interval);
    }

    /**
     * Runs whatever is due.
     *
     * @return list<string> What was done, for the command's output.
     */
    public function run(bool $forceReport = false): array
    {
        $plugin = AssetMonitor::getInstance();
        $settings = $plugin->getSettings();
        $done = [];

        foreach ($plugin->getRecycleBin()->recover() as $line) {
            $done[] = $line;
        }

        if ($plugin->getOperations()->failInterrupted() > 0) {
            $done[] = 'Marked interrupted operations as failed.';
        }

        // Content changes not yet processed (the background job may not have run).
        while ($plugin->getDetection()->processChanges(500) > 0) {
            $done[] = 'Processed content changes.';
        }

        if (($count = $plugin->getExports()->pruneExpired()) > 0) {
            $done[] = "Removed $count expired exports.";
        }

        if (($count = $plugin->getAuditLog()->prune($settings->logRetentionDays)) > 0) {
            $done[] = "Removed $count audit log entries past retention.";
        }

        if ($settings->autoScan) {
            $now = new \DateTime('now', new \DateTimeZone(Craft::$app->getTimeZone()));
            $last = (new Query())->from(ScanRecord::TABLE)->where(['userId' => null, 'type' => [ScanType::FULL->value, ScanType::INCREMENTAL->value]])->max('dateCreated');
            $lastStart = $last ? \craft\helpers\DateTimeHelper::toDateTime($last) ?: null : null;

            if (self::isDue($settings->scanSchedule, $settings->scanWindowStart, $settings->scanWindowEnd, $lastStart, $now)) {
                try {
                    $scan = $plugin->getScans()->start(ScanType::from($settings->scheduledScanType));
                    $done[] = "Queued a scheduled {$scan->type->value} scan (#$scan->id).";
                } catch (ScanInProgressException $exception) {
                    $done[] = 'Scheduled scan skipped: ' . $exception->getMessage();
                }
            }
        }

        if ($settings->autoPurge) {
            foreach ($plugin->getRecycleBin()->expiredIds() as $id) {
                try {
                    $plugin->getRecycleBin()->purge($id, null);
                    $plugin->getAuditLog()->log('purge.item', 'success', "Recycle bin item $id permanently deleted after its retention (automatic purge).");
                    $done[] = "Purged recycle bin item $id.";
                } catch (\Throwable $exception) {
                    $plugin->getAuditLog()->log('purge.item', 'failed', "Recycle bin item $id could not be purged: " . $exception->getMessage());
                }
            }
        }

        if ($plugin->getReports()->sendScheduledReport($forceReport)) {
            $done[] = 'Sent the summary report.';
        }

        return $done;
    }
}
