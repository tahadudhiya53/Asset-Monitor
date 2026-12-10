<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use Craft;
use craft\console\Controller;
use craft\elements\Asset;
use craft\helpers\Console;
use craft\queue\QueueInterface;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ScanStatus;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\errors\ScanInProgressException;
use yii\base\InvalidArgumentException;
use yii\console\ExitCode;

/**
 * Starts, watches and cancels Asset Monitor scans, for cron jobs and deployment scripts.
 *
 * Scans are queued exactly as the control panel queues them (one at a time). With --wait the
 * command also runs Craft's queue until the scan finishes and reports the result.
 *
 * Exit codes: 0 done, 1 the scan failed or was cancelled, 64 bad options, 75 another scan is
 * active (try again later).
 */
class ScanController extends Controller
{
    /** @var bool Run Craft's queue now, until the scan finishes, and report the result. */
    public bool $wait = false;

    /** @var string|null Volume handles, comma-separated (scan/volume). */
    public ?string $volumes = null;

    /** @var string|null Asset IDs, comma-separated (scan/asset). */
    public ?string $ids = null;

    public $defaultAction = 'incremental';

    public function options($actionID): array
    {
        $options = [...parent::options($actionID), 'wait'];

        return match ($actionID) {
            'volume' => [...$options, 'volumes'],
            'asset' => [...$options, 'ids'],
            default => $options,
        };
    }

    /** Scans every asset with every check. */
    public function actionFull(): int
    {
        return $this->start(ScanType::FULL);
    }

    /** Scans assets changed since the last scan (a full scan the first time). */
    public function actionIncremental(): int
    {
        return $this->start(ScanType::INCREMENTAL);
    }

    /** Scans every asset of some volumes: --volumes=images,documents */
    public function actionVolume(): int
    {
        $ids = [];

        foreach (array_filter(array_map('trim', explode(',', (string)$this->volumes))) as $handle) {
            $volume = Craft::$app->getVolumes()->getVolumeByHandle($handle);

            if ($volume === null) {
                $this->stderr("There is no volume “{$handle}”.\n", Console::FG_RED);

                return ExitCode::USAGE;
            }

            $ids[] = (int)$volume->id;
        }

        if ($ids === []) {
            $this->stderr("Give the volumes to scan: --volumes=handle1,handle2\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        return $this->start(ScanType::VOLUME, ['volumeIds' => $ids]);
    }

    /** Scans some assets: --ids=12,34 */
    public function actionAsset(): int
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string)$this->ids))));

        if ($ids === [] || count($ids) !== count(Asset::find()->id($ids)->status(null)->site('*')->unique()->ids())) {
            $this->stderr("Give existing asset IDs: --ids=12,34\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        return $this->start(ScanType::ASSETS, ['assetIds' => $ids]);
    }

    /** Crawls the website (when the crawl is turned on in the settings). */
    public function actionFrontend(): int
    {
        return $this->start(ScanType::FRONTEND);
    }

    /** Shows the active or latest scan. */
    public function actionStatus(): int
    {
        $scans = AssetMonitor::getInstance()->getScans();
        $scan = $scans->active() ?? $scans->latest();

        if ($scan === null) {
            $this->stdout("No scan has run yet.\n");

            return ExitCode::OK;
        }

        $this->stdout(sprintf("#%d %s: %s%s\n", $scan->id, $scan->type->label(), $scan->status->label(), $scan->phase !== null && $scan->status->isActive() ? ' (' . $scan->phase->label() . ', ' . round($scan->phaseProgress() * 100) . '%)' : ''));
        $this->stdout(sprintf("Assets: %s of %s. Warnings: %d. Errors: %d.\n", number_format($scan->processedItems), number_format($scan->totalItems), $scan->warningCount, $scan->errorCount));

        foreach ($scan->detectorStatuses() as $handle => $status) {
            $this->stdout("  $handle: {$status->label()}\n");
        }

        if ($scan->error) {
            $this->stdout("Error: $scan->error\n", Console::FG_RED);
        }

        return ExitCode::OK;
    }

    /** Cancels the active scan. */
    public function actionCancel(): int
    {
        $scans = AssetMonitor::getInstance()->getScans();
        $scan = $scans->active();

        if ($scan === null || !$scans->cancel($scan->id, null)) {
            $this->stdout("No scan is running.\n");

            return ExitCode::OK;
        }

        $this->stdout("Scan #$scan->id cancelled.\n", Console::FG_YELLOW);

        return ExitCode::OK;
    }

    /**
     * @param array{volumeIds?: list<int>, assetIds?: list<int>} $scope
     */
    private function start(ScanType $type, array $scope = []): int
    {
        try {
            $scan = AssetMonitor::getInstance()->getScans()->start($type, $scope);
        } catch (ScanInProgressException $exception) {
            $this->stderr($exception->getMessage() . "\n", Console::FG_YELLOW);

            return ExitCode::TEMPFAIL;
        } catch (InvalidArgumentException $exception) {
            $this->stderr($exception->getMessage() . "\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $this->stdout("{$scan->type->label()} #$scan->id queued.\n", Console::FG_GREEN);

        if (!$this->wait) {
            $this->stdout("It runs with Craft's queue. Add --wait to run it now and see the result.\n");

            return ExitCode::OK;
        }

        return $this->waitFor($scan->id);
    }

    private function waitFor(int $scanId): int
    {
        $scans = AssetMonitor::getInstance()->getScans();
        $last = '';

        while (true) {
            $this->runQueue();
            $scan = $scans->get($scanId);

            if ($scan === null) {
                return ExitCode::UNSPECIFIED_ERROR;
            }

            $line = $scan->phase?->label() . ' ' . round($scan->phaseProgress() * 100) . '%';

            if ($scan->status->isActive() && $line !== $last) {
                $this->stdout("  $line\n");
                $last = $line;
            }

            if ($scan->status === ScanStatus::COMPLETED) {
                $this->stdout(sprintf("Completed in %ds. Assets: %s. Warnings: %d.\n", $scan->durationSeconds ?? 0, number_format($scan->processedItems), $scan->warningCount), Console::FG_GREEN);

                foreach ($scan->summary as $key => $value) {
                    if (is_scalar($value)) {
                        $this->stdout("  $key: $value\n");
                    }
                }

                foreach (array_slice($scan->warnings, 0, 10) as $warning) {
                    $this->stdout("  ! $warning\n", Console::FG_YELLOW);
                }

                return ExitCode::OK;
            }

            if (!$scan->status->isActive()) {
                $this->stderr("The scan {$scan->status->label()}: {$scan->error}\n", Console::FG_RED);

                return ExitCode::UNSPECIFIED_ERROR;
            }

            if ($scans->active()?->id !== $scanId) {
                return ExitCode::UNSPECIFIED_ERROR;
            }

            sleep(1);
        }
    }

    /** Runs every waiting job, as `craft queue/run` does. Tests override it. */
    protected function runQueue(): void
    {
        $queue = Craft::$app->getQueue();

        if ($queue instanceof QueueInterface) {
            $queue->run();
        }
    }
}
