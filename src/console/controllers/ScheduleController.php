<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use craft\console\Controller;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use yii\console\ExitCode;

/**
 * Runs whatever is due. Craft has no scheduler of its own: run this from cron, hourly:
 *
 *     0 * * * * /usr/bin/php /path/to/craft asset-monitor/schedule/run
 *
 * Scheduled scans also need Craft's queue to run (Craft runs it on control panel requests, or
 * run `craft queue/listen` as a service).
 */
class ScheduleController extends Controller
{
    public $defaultAction = 'run';

    public function actionRun(): int
    {
        foreach (AssetMonitor::getInstance()->getSchedule()->run() as $line) {
            $this->stdout("$line\n");
        }

        return ExitCode::OK;
    }
}
