<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use yii\console\ExitCode;

/** CSV reports and the summary email. */
class ReportsController extends Controller
{
    /** @var string Report type: inventory, unused, duplicates, storage, usage, missing, unindexed, oversized, cleanup-history, scan-history, audit-log. */
    public string $type = 'inventory';

    /** @var string|null Where to write the CSV. Default: standard output. */
    public ?string $output = null;

    /** @var bool Email the summary report to the configured recipients now. */
    public bool $email = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'type', 'output', 'email'];
    }

    /** Writes a CSV report (all volumes), or emails the summary with --email. */
    public function actionGenerate(): int
    {
        if ($this->email) {
            $sent = AssetMonitor::getInstance()->getReports()->sendScheduledReport(true);
            $this->stdout($sent ? "Summary sent.\n" : "Nothing sent: add recipients in the settings, and check Craft's email settings.\n", $sent ? Console::FG_GREEN : Console::FG_YELLOW);

            return $sent ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
        }

        $type = ExportType::tryFrom($this->type);

        if ($type === null || !$type->isCsv()) {
            $this->stderr("Unknown report type “{$this->type}”.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $handle = $this->output !== null ? @fopen($this->output, 'xb') : fopen('php://stdout', 'wb');

        if ($handle === false) {
            $this->stderr("Can’t write to {$this->output} (it must not exist yet).\n", Console::FG_RED);

            return ExitCode::CANTCREAT;
        }

        $rows = AssetMonitor::getInstance()->getExports()->writeCsv($type, [], null, $handle);
        fclose($handle);

        if ($this->output !== null) {
            $this->stdout("Wrote $rows rows to {$this->output}.\n", Console::FG_GREEN);
        }

        return ExitCode::OK;
    }
}
