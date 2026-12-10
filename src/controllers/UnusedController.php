<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use yii\web\Response;

/** Unused Assets: the potentially unused ones, with why, and the way to clean them up safely. */
class UnusedController extends BaseController
{
    protected function permissions(): array
    {
        return ['index' => AssetMonitor::PERMISSION_ASSETS];
    }

    public function actionIndex(): Response
    {
        $criteria = $this->criteria(['usage' => UsageStatus::UNUSED->value]);
        $plugin = $this->plugin();
        $user = $this->user();
        $settings = $plugin->getSettings();
        $lastFull = $plugin->getScans()->latestCompleted([ScanType::FULL]);
        $variables = $this->listVariables($criteria);

        return $this->renderTemplate('asset-monitor/unused/_index', $variables + [
            'page' => $plugin->getAssetList()->page($criteria, $user),
            'totals' => $plugin->getStorage()->totals($user),
            'lastFull' => $lastFull,
            'settings' => $settings,
            'disabledDetectors' => $plugin->getDetection()->disabledRequired(),
            'frontendOff' => !$settings->frontendScanEnabled,
        ]);
    }
}
