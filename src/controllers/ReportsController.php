<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/** Creating reports, downloading prepared exports, and sending the summary email. */
class ReportsController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_LOGS,
            'create' => AssetMonitor::PERMISSION_EXPORT,
            'download' => AssetMonitor::PERMISSION_EXPORT,
            'send' => AssetMonitor::PERMISSION_SETTINGS,
        ];
    }

    protected function postActions(): array
    {
        return ['create', 'send'];
    }

    public function actionIndex(): Response
    {
        return $this->redirect('asset-monitor/history?tab=reports');
    }

    /** A report, downloaded at once (small) or prepared in the queue (large, or when asked). */
    public function actionCreate(): Response
    {
        $type = ExportType::from($this->bodyChoice('type', array_map(static fn(ExportType $t): string => $t->value, ExportType::csvTypes())));

        // Each report needs the permission of the page it comes from.
        $this->requirePermission(match ($type) {
            ExportType::DUPLICATES => AssetMonitor::PERMISSION_DUPLICATES,
            ExportType::STORAGE => AssetMonitor::PERMISSION_STORAGE,
            ExportType::USAGE => AssetMonitor::PERMISSION_USAGE,
            ExportType::MISSING, ExportType::UNINDEXED, ExportType::OVERSIZED => AssetMonitor::PERMISSION_ISSUES,
            ExportType::CLEANUP_HISTORY, ExportType::SCAN_HISTORY, ExportType::AUDIT_LOG => AssetMonitor::PERMISSION_LOGS,
            default => AssetMonitor::PERMISSION_ASSETS,
        });

        if ($type === ExportType::AUDIT_LOG) {
            $this->requireAdmin(false);
        }

        if ($this->request->getBodyParam('background')) {
            $this->plugin()->getExports()->queue($type, [], $this->user());
            $this->setSuccessFlash(Craft::t('asset-monitor', 'The report is being prepared. It will be listed here when ready.'));

            return $this->redirect('asset-monitor/history?tab=reports');
        }

        return $this->exportResponse($type, []);
    }

    /** A prepared export, only for the person who asked for it, until it expires. */
    public function actionDownload(): Response
    {
        $export = $this->plugin()->getExports()->downloadable((int)$this->queryInt('id'), $this->user())
            ?? throw new NotFoundHttpException(Craft::t('asset-monitor', 'The export doesn’t exist or has expired.'));
        $this->response->getHeaders()->set('X-Content-Type-Options', 'nosniff');

        return $this->response->sendFile($export['fullPath'], (string)$export['filename'], [
            'mimeType' => str_ends_with((string)$export['filename'], '.zip') ? 'application/zip' : 'text/csv',
            'inline' => false,
        ]);
    }

    /** Sends the summary email now, to check the recipients and Craft's email settings. */
    public function actionSend(): ?Response
    {
        if (!$this->plugin()->getReports()->sendScheduledReport(true)) {
            return $this->asFailure(Craft::t('asset-monitor', 'The report could not be sent. Add recipients, and check Craft’s email settings.'));
        }

        return $this->asSuccess(Craft::t('asset-monitor', 'Report sent.'));
    }
}
