<?php

namespace Tahadudhiya\AssetMonitor\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\services\RecycleBin;
use yii\console\ExitCode;

/** Restoring and permanently deleting recycle bin items. */
class RecycleBinController extends Controller
{
    /** @var string|null Recycle bin item IDs, comma-separated. */
    public ?string $ids = null;

    /** @var bool Restore as new assets (when the original can't be restored exactly). */
    public bool $asNew = false;

    /** @var bool Purge every item past its retention. */
    public bool $expired = false;

    /** @var bool Don't ask before purging (for scripts). */
    public bool $confirm = false;

    public function options($actionID): array
    {
        return match ($actionID) {
            'restore' => [...parent::options($actionID), 'ids', 'asNew'],
            'purge' => [...parent::options($actionID), 'ids', 'expired', 'confirm'],
            default => parent::options($actionID),
        };
    }

    /** Lists what is in the recycle bin. */
    public function actionIndex(): int
    {
        foreach (AssetMonitor::getInstance()->getRecycleBin()->listQuery(null)->orderBy(['id' => SORT_DESC])->limit(200)->all() as $row) {
            $this->stdout(sprintf("  #%d %-12s %s/%s  expires %s\n", $row['id'], $row['status'], $row['volumeHandle'], $row['path'], $row['expiresAt'] ?? '-'));
        }

        return ExitCode::OK;
    }

    /** Restores items: --ids=1,2 [--as-new] */
    public function actionRestore(): int
    {
        $failed = 0;

        foreach ($this->ids() as $id) {
            try {
                $assetId = AssetMonitor::getInstance()->getRecycleBin()->restore($id, $this->asNew ? RecycleBin::MODE_NEW : RecycleBin::MODE_EXACT, null);
                AssetMonitor::getInstance()->getAuditLog()->log('restore.item', 'success', "Recycle bin item $id restored from the console.", ['mode' => $this->asNew ? 'new' : 'exact'], assetId: $assetId);
                $this->stdout("  #$id restored as asset $assetId.\n", Console::FG_GREEN);
            } catch (CleanupException $exception) {
                $failed++;
                $this->stderr("  #$id: {$exception->getMessage()}\n", Console::FG_RED);
            }
        }

        return $failed > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /** Permanently deletes items: --ids=1,2 or --expired. Asks first unless --confirm. */
    public function actionPurge(): int
    {
        $bin = AssetMonitor::getInstance()->getRecycleBin();
        $ids = $this->expired ? $bin->expiredIds() : $this->ids();

        if ($ids === []) {
            $this->stdout("Nothing to purge.\n");

            return ExitCode::OK;
        }

        // Yii's confirm() answers yes when nobody can be asked: without a terminal, only --confirm counts.
        if (!$this->confirm && (!$this->interactive || !$this->confirm(sprintf('Permanently delete %d items? This can’t be undone.', count($ids))))) {
            $this->stdout("Nothing was changed.\n");

            return ExitCode::OK;
        }

        $failed = 0;

        foreach ($ids as $id) {
            try {
                $bin->purge($id, null);
                AssetMonitor::getInstance()->getAuditLog()->log('purge.item', 'success', "Recycle bin item $id permanently deleted from the console.");
                $this->stdout("  #$id permanently deleted.\n", Console::FG_GREEN);
            } catch (CleanupException $exception) {
                $failed++;
                $this->stderr("  #$id: {$exception->getMessage()}\n", Console::FG_RED);
            }
        }

        return $failed > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * @return list<int>
     */
    private function ids(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string)$this->ids))));
    }
}
