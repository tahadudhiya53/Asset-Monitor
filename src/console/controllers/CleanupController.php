<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\helpers\Size;
use yii\console\ExitCode;

/**
 * Moving potentially unused assets to the recycle bin, with exactly the checks the control panel
 * applies. `dry-run` never changes anything. `run` asks for confirmation unless --confirm is given,
 * makes its own dry run, and moves only what that dry run found eligible, each checked again first.
 */
class CleanupController extends Controller
{
    /** @var string|null Asset IDs, comma-separated. Without it: every potentially unused asset (up to the bulk limit). */
    public ?string $ids = null;

    /** @var bool Don't ask before moving (for scripts). */
    public bool $confirm = false;

    /** @var string|null Why, for the recycle bin and the log. */
    public ?string $reason = null;

    public function options($actionID): array
    {
        return match ($actionID) {
            'run' => [...parent::options($actionID), 'ids', 'confirm', 'reason'],
            default => [...parent::options($actionID), 'ids'],
        };
    }

    /** Shows what a cleanup would do. Changes nothing. */
    public function actionDryRun(): int
    {
        try {
            $preview = AssetMonitor::getInstance()->getCleanup()->preview($this->assetIds(), null, 'Console dry run');
        } catch (CleanupException $exception) {
            $this->stderr($exception->getMessage() . "\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $this->report($preview);

        return ExitCode::OK;
    }

    /** Moves eligible assets to the recycle bin. */
    public function actionRun(): int
    {
        $cleanup = AssetMonitor::getInstance()->getCleanup();

        try {
            $preview = $cleanup->preview($this->assetIds(), null, $this->reason ?? 'Console cleanup');
        } catch (CleanupException $exception) {
            $this->stderr($exception->getMessage() . "\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $this->report($preview);

        if ($preview['eligible'] === 0) {
            $this->stdout("Nothing to move.\n");

            return ExitCode::OK;
        }

        // Yii's confirm() answers yes when nobody can be asked: without a terminal, only --confirm counts.
        if (!$this->confirm && (!$this->interactive || !$this->confirm(sprintf('Move %d assets (%s) to the recycle bin?', $preview['eligible'], Size::format($preview['bytes']))))) {
            $this->stdout("Nothing was changed.\n");

            return ExitCode::OK;
        }

        try {
            $cleanup->confirm($preview['id'], $preview['token'], null, true);
        } catch (CleanupException $exception) {
            $this->stderr($exception->getMessage() . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $operation = AssetMonitor::getInstance()->getOperations()->get($preview['id']);

        foreach ($operation['items'] ?? [] as $item) {
            $this->stdout(sprintf("  %-8s %s %s\n", $item['result'], $item['filename'], implode(' ', $item['reasons'] ?? [])));
        }

        $this->stdout(sprintf("Moved %d, failed %d, skipped %d.\n", (int)$operation['succeeded'], (int)$operation['failed'], (int)$operation['skipped']), Console::FG_GREEN);

        return (int)$operation['failed'] > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * @return list<int>
     */
    private function assetIds(): array
    {
        if ($this->ids !== null) {
            return array_values(array_filter(array_map('intval', explode(',', $this->ids))));
        }

        return AssetMonitor::getInstance()->getCleanup()->candidateIds(null, AssetMonitor::getInstance()->getSettings()->maxBulkCleanup);
    }

    /**
     * @param array{items: list<array<string, mixed>>, eligible: int, bytes: int} $preview
     */
    private function report(array $preview): void
    {
        foreach ($preview['items'] as $item) {
            $this->stdout(sprintf("  %-8s #%d %s (%s)\n", $item['result'], $item['assetId'], $item['filename'], Size::format((int)$item['size'])), $item['result'] === 'eligible' ? Console::FG_GREEN : Console::FG_YELLOW);

            foreach ($item['reasons'] as $reason) {
                $this->stdout("           - $reason\n");
            }
        }

        $this->stdout(sprintf("Eligible: %d of %d (%s).\n", $preview['eligible'], count($preview['items']), Size::format($preview['bytes'])), Console::BOLD);
    }
}
