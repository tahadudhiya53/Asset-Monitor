<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\services\Navigation;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/** Overview: totals, the scan in progress, storage and charts. And redirects from old addresses. */
class OverviewController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_DASHBOARD,
            'progress' => AssetMonitor::PERMISSION_DASHBOARD,
            // Only redirects; the page it leads to checks its own permission.
            'legacy' => [],
        ];
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('asset-monitor/overview/_index', $this->plugin()->getPageData()->overview($this->user(), $this->can(AssetMonitor::PERMISSION_STORAGE)) + [
            'canScan' => $this->can(AssetMonitor::PERMISSION_RUN_SCANS),
            'canCancel' => $this->can(AssetMonitor::PERMISSION_CANCEL_SCANS),
        ]);
    }

    /** The scan in progress (or the last), polled while a scan runs. */
    public function actionProgress(): Response
    {
        $this->requireAcceptsJson();
        $scans = $this->plugin()->getScans();
        $scan = $scans->active() ?? $scans->latest();

        return $this->asJson(['scan' => $scan?->toArray(), 'active' => $scan !== null && $scan->status->isActive()]);
    }

    /** An address of an earlier version: sends the user where that page is now. */
    public function actionLegacy(string $from): Response
    {
        $to = Navigation::legacyRedirects()[$from] ?? throw new NotFoundHttpException();

        return $this->redirect($to, 301);
    }
}
