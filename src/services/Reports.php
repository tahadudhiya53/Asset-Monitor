<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\helpers\UrlHelper;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ScanStatus;
use Tahadudhiya\AssetMonitor\helpers\Size;
use Tahadudhiya\AssetMonitor\models\Scan;
use Tahadudhiya\AssetMonitor\records\AuditLogRecord;
use yii\base\Component;

/**
 * Email notifications and summary reports, sent with Craft's own mailer to the recipients in the
 * settings. With no recipients, nothing is sent. Emails hold totals and links, never file
 * contents, signed URLs or credentials.
 */
class Reports extends Component
{
    public const REPORT_SENT = 'report.sent';
    public const ALERT_SENT = 'alert.sent';

    public function scanFinished(Scan $scan): void
    {
        $settings = AssetMonitor::getInstance()->getSettings();

        if ($scan->status === ScanStatus::COMPLETED && $settings->notifyScanComplete) {
            $this->send(
                Craft::t('asset-monitor', 'Asset Monitor: {type} completed', ['type' => $scan->type->label()]),
                Craft::t('asset-monitor', '{type} completed in {seconds, number} seconds with {warnings, number} warnings.', ['type' => $scan->type->label(), 'seconds' => $scan->durationSeconds ?? 0, 'warnings' => $scan->warningCount]) . "\n\n" . $this->summaryText(),
            );
        }

        if ($scan->status === ScanStatus::FAILED && $settings->notifyScanFailure) {
            $this->send(
                Craft::t('asset-monitor', 'Asset Monitor: {type} failed', ['type' => $scan->type->label()]),
                Craft::t('asset-monitor', '{type} failed: {error}', ['type' => $scan->type->label(), 'error' => $scan->error ?? '']) . "\n\n" . UrlHelper::cpUrl('asset-monitor/history'),
            );
        }
    }

    public function cleanupFinished(int $operationId): void
    {
        if (!AssetMonitor::getInstance()->getSettings()->notifyCleanup) {
            return;
        }

        $operation = AssetMonitor::getInstance()->getOperations()->get($operationId);

        if ($operation === null) {
            return;
        }

        $this->send(
            Craft::t('asset-monitor', 'Asset Monitor: cleanup finished'),
            Craft::t('asset-monitor', '{done, number} moved to the recycle bin, {failed, number} failed, {skipped, number} skipped. Original storage removed: {size}.', [
                'done' => (int)$operation['succeeded'], 'failed' => (int)$operation['failed'], 'skipped' => (int)$operation['skipped'], 'size' => Size::format((int)$operation['bytes']),
            ]) . "\n\n" . UrlHelper::cpUrl('asset-monitor/history/operations/' . $operationId),
        );
    }

    /** Warns, at most once a day, when storage is over the threshold. */
    public function checkStorageThreshold(): void
    {
        $plugin = AssetMonitor::getInstance();

        if (!$plugin->getSettings()->notifyStorageThreshold || $plugin->getSettings()->storageWarningMb === null) {
            return;
        }

        $bytes = $plugin->getStorage()->totals(null)['bytes'];

        if (!$plugin->getStorage()->overThreshold($bytes) || $this->sentSince(self::ALERT_SENT, 86400)) {
            return;
        }

        if ($this->send(Craft::t('asset-monitor', 'Asset Monitor: storage over {limit, number} MB', ['limit' => $plugin->getSettings()->storageWarningMb]), $this->summaryText())) {
            $plugin->getAuditLog()->log(self::ALERT_SENT, 'success', Craft::t('asset-monitor', 'Storage alert sent: {size}.', ['size' => Size::format($bytes)]));
        }
    }

    /** Sends the summary report if one is due by the report frequency. */
    public function sendScheduledReport(bool $force = false): bool
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $interval = match ($settings->reportFrequency) {
            'daily' => 86400 - 3600,
            'weekly' => 7 * 86400 - 3600,
            'monthly' => 28 * 86400,
            default => null,
        };

        if (!$force && ($interval === null || $this->sentSince(self::REPORT_SENT, $interval))) {
            return false;
        }

        $sent = $this->send(Craft::t('asset-monitor', 'Asset Monitor report for {site}', ['site' => Craft::$app->getSystemName()]), $this->summaryText());

        if ($sent) {
            AssetMonitor::getInstance()->getAuditLog()->log(self::REPORT_SENT, 'success', Craft::t('asset-monitor', 'Summary report sent to {count, number} recipients.', ['count' => count($settings->reportRecipients)]));
        }

        return $sent;
    }

    /** The summary as plain text: the same totals as the dashboard, over every volume. */
    public function summaryText(): string
    {
        $plugin = AssetMonitor::getInstance();
        $totals = $plugin->getStorage()->totals(null);
        $last = $plugin->getScans()->latestCompleted();
        $lines = [
            Craft::t('asset-monitor', 'Assets: {count, number} ({size})', ['count' => $totals['assets'], 'size' => Size::format($totals['bytes'])]),
            Craft::t('asset-monitor', 'Used: {count, number}', ['count' => $totals['counts']['used'] ?? 0]),
            Craft::t('asset-monitor', 'Potentially unused: {count, number} ({size})', ['count' => $totals['counts']['unused'] ?? 0, 'size' => Size::format($totals['statusBytes']['unused'] ?? 0)]),
            Craft::t('asset-monitor', 'Uncertain: {count, number}', ['count' => $totals['counts']['uncertain'] ?? 0]),
            Craft::t('asset-monitor', 'Duplicates: {count, number} (could save {size})', ['count' => $totals['duplicates']['count'], 'size' => Size::format($totals['duplicates']['savings'])]),
            Craft::t('asset-monitor', 'Missing files: {count, number}', ['count' => $totals['missing']]),
            Craft::t('asset-monitor', 'Recycle bin: {count, number} ({size})', ['count' => $totals['recycleBin']['count'], 'size' => Size::format($totals['recycleBin']['backupBytes'])]),
            Craft::t('asset-monitor', 'Last full scan: {date}', ['date' => $last?->completedAt?->format('Y-m-d H:i') ?? '—']),
            '',
            Craft::t('asset-monitor', '“Potentially unused” means no reference was found by the checks that ran. Assets can still be used outside Craft.'),
            UrlHelper::cpUrl('asset-monitor'),
        ];

        return implode("\n", $lines);
    }

    /**
     * Sends one email to every recipient. Returns whether it was sent.
     */
    public function send(string $subject, string $body): bool
    {
        $recipients = AssetMonitor::getInstance()->getSettings()->reportRecipients;

        if ($recipients === []) {
            return false;
        }

        try {
            return Craft::$app->getMailer()->compose()->setTo($recipients)->setSubject($subject)->setTextBody($body)->send();
        } catch (\Throwable $exception) {
            Craft::error('Asset Monitor could not send an email: ' . $exception->getMessage(), __METHOD__);

            return false;
        }
    }

    private function sentSince(string $action, int $seconds): bool
    {
        return (new Query())
            ->from(AuditLogRecord::TABLE)
            ->where(['action' => $action])
            ->andWhere(['>=', 'dateCreated', \craft\helpers\Db::prepareDateForDb((new \DateTime())->modify("-$seconds seconds"))])
            ->exists();
    }
}
