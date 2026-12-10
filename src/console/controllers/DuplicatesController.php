<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\helpers\Size;
use yii\console\ExitCode;

/** Duplicate detection outside a full scan. */
class DuplicatesController extends Controller
{
    public $defaultAction = 'scan';

    /**
     * Hashes every file that shares its size with another and not yet hashed, then lists the
     * duplicate groups. Run after a scan has read the assets.
     */
    public function actionScan(): int
    {
        $hashes = AssetMonitor::getInstance()->getHashes();
        $settings = AssetMonitor::getInstance()->getSettings();
        $after = 0;
        $total = 0;

        do {
            [$last, $count, $warnings] = $hashes->batch(null, null, $after, $settings->hashBatchSize);
            $total += $count;
            $after = $last ?? $after;

            foreach ($warnings as $warning) {
                $this->stderr("  ! $warning\n", Console::FG_YELLOW);
            }
        } while ($last !== null);

        $hashes->refreshFlags();
        $groups = $hashes->groupsQuery(null)->orderBy(['savings' => SORT_DESC])->limit(20)->all();
        $this->stdout("Hashed $total files.\n", Console::FG_GREEN);

        foreach ($groups as $group) {
            $this->stdout(sprintf("  %s… %d copies of %s (could save %s)\n", substr((string)$group['contentHash'], 0, 12), (int)$group['members'], Size::format((int)$group['size']), Size::format((int)$group['savings'])));
        }

        return ExitCode::OK;
    }
}
