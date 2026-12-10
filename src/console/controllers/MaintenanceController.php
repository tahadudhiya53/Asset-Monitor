<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use yii\console\ExitCode;

/** Housekeeping. */
class MaintenanceController extends Controller
{
    /** Removes audit log entries older than the retention setting. */
    public function actionPruneLogs(): int
    {
        $count = AssetMonitor::getInstance()->getAuditLog()->prune(AssetMonitor::getInstance()->getSettings()->logRetentionDays);
        $this->stdout("Removed $count entries.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /** Finishes or undoes recycle bin moves and restores that were interrupted. */
    public function actionRecover(): int
    {
        $done = AssetMonitor::getInstance()->getRecycleBin()->recover();
        $this->stdout(($done === [] ? 'Nothing was interrupted.' : implode("\n", $done)) . "\n");

        return ExitCode::OK;
    }

    /** Writes every recycle bin manifest next to the backups (for recovery without the plugin). */
    public function actionWriteManifest(): int
    {
        foreach (AssetMonitor::getInstance()->getRecycleBin()->writeManifestFile('manual') as $path) {
            $this->stdout("Wrote $path\n", Console::FG_GREEN);
        }

        return ExitCode::OK;
    }

    /** Reads every pending content change now, instead of waiting for the queue. */
    public function actionProcessChanges(): int
    {
        $total = 0;

        while (($count = AssetMonitor::getInstance()->getDetection()->processChanges(500)) > 0) {
            $total += $count;
        }

        $this->stdout("Processed $total changes.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}
