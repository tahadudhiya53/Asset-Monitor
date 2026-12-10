<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\helpers\Size;
use yii\console\ExitCode;

/** Storage totals and snapshots. */
class StorageController extends Controller
{
    public $defaultAction = 'report';

    /** Prints storage totals, by usage status and by volume. */
    public function actionReport(): int
    {
        $storage = AssetMonitor::getInstance()->getStorage();
        $totals = $storage->totals(null);

        $this->stdout(sprintf("Assets: %s, %s, in %d volumes\n", number_format($totals['assets']), Size::format($totals['bytes']), $totals['volumes']), Console::BOLD);

        foreach (UsageStatus::ordered() as $status) {
            $this->stdout(sprintf("  %-20s %8s  %s\n", $status->label(), number_format($totals['counts'][$status->value] ?? 0), Size::format($totals['statusBytes'][$status->value] ?? 0)));
        }

        $this->stdout(sprintf("Potential savings (unused, not protected): %s\n", Size::format($totals['potentialSavings'])));
        $this->stdout(sprintf("Duplicates: %s assets; keeping one copy each would save %s\n", number_format($totals['duplicates']['count']), Size::format($totals['duplicates']['savings'])));
        $this->stdout(sprintf("Recycle bin: %s items, %s of backups\n", number_format($totals['recycleBin']['count']), Size::format($totals['recycleBin']['backupBytes'])));
        $this->stdout("By volume:\n");

        foreach ($storage->breakdown('volume', null) as $row) {
            $this->stdout(sprintf("  %-30s %8s  %s\n", $row['label'], number_format($row['count']), Size::format($row['bytes'])));
        }

        return ExitCode::OK;
    }

    /** Records today's storage totals for the growth charts. */
    public function actionSnapshot(): int
    {
        $id = AssetMonitor::getInstance()->getStorage()->takeSnapshot();
        $this->stdout("Snapshot #$id saved.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}
