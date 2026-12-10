<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use yii\web\Response;

/** Storage Analytics. */
class StorageController extends BaseController
{
    protected function permissions(): array
    {
        return ['index' => AssetMonitor::PERMISSION_STORAGE, 'export' => [AssetMonitor::PERMISSION_STORAGE, AssetMonitor::PERMISSION_EXPORT]];
    }

    public function actionIndex(): Response
    {
        $storage = $this->plugin()->getStorage();
        $user = $this->user();
        $totals = $storage->totals($user);
        $history = $storage->history(365);
        $latest = $history === [] ? null : end($history);

        return $this->renderTemplate('asset-monitor/storage/_index', [
            'totals' => $totals,
            'byVolume' => $storage->breakdown('volume', $user, 50),
            'byKind' => $storage->breakdown('kind', $user, 30),
            'byExtension' => $storage->breakdown('extension', $user, 30),
            'byFolder' => $storage->breakdown('folder', $user, 25),
            'largest' => $this->plugin()->getAssetList()->withAssets(array_map(static fn(array $row): array => $row + ['volumeId' => $row['volumeId']], $storage->largest($user, 25))),
            'history' => $history,
            'transformBytes' => $latest['transformBytes'] ?? null,
            'unindexedBytes' => $this->plugin()->getIssues()->unindexedBytes($user),
            'extra' => $storage->extraRows($totals),
            'settings' => $this->plugin()->getSettings(),
            'overThreshold' => $storage->overThreshold(),
            'canExport' => $this->can(AssetMonitor::PERMISSION_EXPORT),
            'softDeleteDays' => (int)floor((int)Craft::$app->getConfig()->getGeneral()->softDeleteDuration / 86400),
        ]);
    }

    public function actionExport(): Response
    {
        return $this->exportResponse(ExportType::STORAGE, []);
    }
}
