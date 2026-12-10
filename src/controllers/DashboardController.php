<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use yii\web\Response;

/** The dashboard, and the progress the dashboard polls while a scan runs. */
class DashboardController extends BaseController
{
    protected function permissions(): array
    {
        return ['index' => AssetMonitor::PERMISSION_DASHBOARD, 'progress' => AssetMonitor::PERMISSION_DASHBOARD];
    }

    public function actionIndex(): Response
    {
        $plugin = $this->plugin();
        $scans = $plugin->getScans();
        $user = $this->user();
        $lastFull = $scans->latestCompleted([ScanType::FULL]);

        return $this->renderTemplate('asset-monitor/dashboard/_index', [
            'totals' => $plugin->getStorage()->totals($user),
            'issueCounts' => $plugin->getIssues()->counts($user),
            'activeScan' => $scans->active(),
            'latestScan' => $scans->latest(),
            'lastFull' => $lastFull,
            'lastScan' => $scans->latestCompleted([ScanType::FULL, ScanType::INCREMENTAL, ScanType::VOLUME, ScanType::ASSETS]),
            'history' => $plugin->getStorage()->history(365),
            'byKind' => $plugin->getStorage()->breakdown('kind', $user, 12),
            'byVolume' => $plugin->getStorage()->breakdown('volume', $user, 12),
            'disabledDetectors' => $plugin->getDetection()->disabledRequired(),
            'pendingChanges' => $plugin->getDetection()->pendingChanges(),
            'overThreshold' => $plugin->getStorage()->overThreshold(),
            'reclaimedHistory' => $this->reclaimedHistory(),
            'canScan' => $this->can(AssetMonitor::PERMISSION_RUN_SCANS),
            'canCancel' => $this->can(AssetMonitor::PERMISSION_CANCEL_SCANS),
        ]);
    }

    /**
     * Original storage removed by the recycle bin, per month.
     *
     * @return list<array{month: string, bytes: int}>
     */
    private function reclaimedHistory(): array
    {
        $rows = (new \craft\db\Query())
            ->select(['dateDeleted', 'size'])
            ->from(\Tahadudhiya\AssetMonitor\records\RecycleBinRecord::TABLE)
            ->where(['status' => ['quarantined', 'purged']])
            ->andWhere(['not', ['dateDeleted' => null]])
            ->andWhere(['>=', 'dateDeleted', \craft\helpers\Db::prepareDateForDb((new \DateTime())->modify('-12 months'))])
            ->all();
        $months = [];

        foreach ($rows as $row) {
            $month = substr((string)$row['dateDeleted'], 0, 7);
            $months[$month] = ($months[$month] ?? 0) + (int)$row['size'];
        }

        ksort($months);

        return array_map(static fn(string $month, int $bytes): array => ['month' => $month, 'bytes' => $bytes], array_keys($months), array_values($months));
    }

    public function actionProgress(): Response
    {
        $this->requireAcceptsJson();
        $scans = $this->plugin()->getScans();
        $scan = $scans->active() ?? $scans->latest();

        return $this->asJson(['scan' => $scan?->toArray(), 'active' => $scan !== null && $scan->status->isActive()]);
    }
}
