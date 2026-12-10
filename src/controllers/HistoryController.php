<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use Tahadudhiya\AssetMonitor\enums\OperationStatus;
use Tahadudhiya\AssetMonitor\enums\OperationType;
use Tahadudhiya\AssetMonitor\enums\ScanStatus;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * History & Reports: scans, operations, the audit log and exports. Read-only: nothing here edits
 * or deletes a record.
 */
class HistoryController extends BaseController
{
    public const TABS = ['scans', 'operations', 'log', 'reports'];

    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_LOGS,
            'scan' => AssetMonitor::PERMISSION_LOGS,
            'operation' => AssetMonitor::PERMISSION_LOGS,
            'export' => [AssetMonitor::PERMISSION_LOGS, AssetMonitor::PERMISSION_EXPORT],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(): array
    {
        $text = function(string $name, string $pattern): ?string {
            $value = $this->request->getQueryParam($name);

            return is_string($value) && preg_match($pattern, $value) ? $value : null;
        };
        $to = $this->queryDate('to');

        return [
            'from' => $this->queryDate('from'),
            'to' => $to?->modify('+1 day'),
            'status' => $text('status', '/^[a-z-]{1,16}$/'),
            'action' => $text('action', '/^[a-z.-]{1,48}$/'),
            'type' => $text('type', '/^[a-z-]{1,24}$/'),
            'userId' => $this->queryInt('userId'),
            'volumeId' => $this->queryInt('volumeId'),
        ];
    }

    public function actionIndex(): Response
    {
        $tab = $this->queryChoice('tab', self::TABS, 'scans');
        $plugin = $this->plugin();
        $user = $this->user();
        $filters = $this->filters();
        $pageSize = $plugin->getSettings()->pageSize;
        $page = (int)$this->queryInt('page', 1);
        $variables = ['tab' => $tab, 'filters' => $filters, 'canExport' => $this->can(AssetMonitor::PERMISSION_EXPORT)];

        if ($tab === 'reports') {
            return $this->renderTemplate('asset-monitor/history/_index', $variables + [
                'exports' => $plugin->getExports()->forUser($user),
                'exportTypes' => ExportType::csvTypes(),
                'canSend' => $this->can(AssetMonitor::PERMISSION_SETTINGS),
            ]);
        }

        $query = match ($tab) {
            'operations' => $plugin->getOperations()->listQuery($filters),
            'log' => $plugin->getAuditLog()->query($filters),
            default => $plugin->getScans()->historyQuery($filters),
        };

        // Log entries about volumes the user can't view stay hidden from them.
        if ($tab === 'log' && !$user->admin) {
            $query->andWhere(['or', ['log.volumeId' => null], ['log.volumeId' => $plugin->getAccess()->viewableVolumeIds($user) ?: [0]]]);
        }

        $total = (int)(clone $query)->count();

        return $this->renderTemplate('asset-monitor/history/_index', $variables + [
            'rows' => $query->orderBy(['id' => SORT_DESC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all(),
            'pageInfo' => $this->pageInfo($total, $page, $pageSize),
            'users' => $plugin->getAuditLog()->users(),
            'volumes' => $this->viewableVolumes(),
            'scanTypes' => ScanType::cases(),
            'scanStatuses' => ScanStatus::cases(),
            'operationTypes' => OperationType::cases(),
            'operationStatuses' => OperationStatus::cases(),
            'snapshots' => $tab === 'scans' ? array_slice(array_reverse($plugin->getStorage()->history(365)), 0, 30) : [],
        ]);
    }

    public function actionScan(int $scanId): Response
    {
        $scan = $this->plugin()->getScans()->get($scanId) ?? throw new NotFoundHttpException();

        return $this->renderTemplate('asset-monitor/history/_scan', [
            'scan' => $scan,
            'detectors' => $this->plugin()->getDetection()->all(),
            'log' => $this->plugin()->getAuditLog()->query(['scanId' => $scanId])->orderBy(['id' => SORT_ASC])->limit(100)->all(),
            'canCancel' => $this->can(AssetMonitor::PERMISSION_CANCEL_SCANS),
        ]);
    }

    public function actionOperation(int $operationId): Response
    {
        $operation = $this->plugin()->getOperations()->get($operationId) ?? throw new NotFoundHttpException();

        return $this->renderTemplate('asset-monitor/history/_operation', [
            'operation' => $operation,
            'type' => OperationType::from((string)$operation['type']),
            'status' => OperationStatus::from((string)$operation['status']),
        ]);
    }

    public function actionExport(): Response
    {
        $type = match ($this->queryChoice('tab', self::TABS, 'scans')) {
            'operations' => ExportType::CLEANUP_HISTORY,
            'log' => ExportType::AUDIT_LOG,
            default => ExportType::SCAN_HISTORY,
        };

        // The audit log covers every volume: only admins export it whole.
        if ($type === ExportType::AUDIT_LOG) {
            $this->requireAdmin(false);
        }

        return $this->exportResponse($type, array_filter($this->filters(), static fn(mixed $v): bool => $v !== null));
    }
}
