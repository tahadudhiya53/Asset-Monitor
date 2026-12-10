<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use Tahadudhiya\AssetMonitor\enums\IssueStatus;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Asset Issues: missing files, unindexed files, oversized assets and other problems. Nothing is
 * changed automatically; unindexed files can be kept, or moved to the recycle bin after a dry run.
 */
class IssuesController extends BaseController
{
    public const TABS = ['missing', 'unindexed', 'oversized', 'other'];

    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_ISSUES,
            'export' => [AssetMonitor::PERMISSION_ISSUES, AssetMonitor::PERMISSION_EXPORT],
            'keep' => [AssetMonitor::PERMISSION_ISSUES, AssetMonitor::PERMISSION_PROTECT],
            'unkeep' => [AssetMonitor::PERMISSION_ISSUES, AssetMonitor::PERMISSION_PROTECT],
            'unindexed-preview' => [AssetMonitor::PERMISSION_ISSUES, AssetMonitor::PERMISSION_RECYCLE],
            'unindexed-run' => [AssetMonitor::PERMISSION_ISSUES, AssetMonitor::PERMISSION_RECYCLE],
        ];
    }

    protected function postActions(): array
    {
        return ['keep', 'unkeep', 'unindexed-preview', 'unindexed-run'];
    }

    public function actionIndex(): Response
    {
        $tab = $this->queryChoice('tab', self::TABS, 'missing');
        $user = $this->user();
        $plugin = $this->plugin();
        $pageSize = $plugin->getSettings()->pageSize;
        $variables = ['tab' => $tab, 'issueCounts' => $plugin->getIssues()->counts($user), 'totals' => $plugin->getStorage()->totals($user)];

        if ($tab === 'unindexed') {
            $page = $this->queryInt('page', 1);
            $query = $plugin->getIssues()->query(IssueType::UNINDEXED, $user);
            $total = (int)(clone $query)->count();
            $variables += [
                'files' => $query->orderBy(['issues.size' => SORT_DESC, 'issues.id' => SORT_ASC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all(),
                'pageInfo' => $this->pageInfo($total, $page, $pageSize),
                'canKeep' => $this->can(AssetMonitor::PERMISSION_PROTECT),
                'canRecycle' => $this->can(AssetMonitor::PERMISSION_RECYCLE) && $plugin->getSettings()->cleanupEnabled,
                'storageErrors' => $plugin->getIssues()->query(IssueType::STORAGE_ERROR, $user)->limit(50)->all(),
            ];
        } elseif ($tab === 'other') {
            $variables += [
                'unresolved' => $plugin->getIssues()->query(IssueType::UNRESOLVED_REFERENCE, $user)->orderBy(['issues.dateUpdated' => SORT_DESC])->limit(200)->all(),
                'empty' => $plugin->getAssetList()->page(['health' => 'empty'], $user, 50),
                'unexpected' => $plugin->getAssetList()->page(['health' => 'unexpected'], $user, 50),
                'inaccessible' => $plugin->getAssetList()->page(['health' => 'inaccessible'], $user, 50),
                'hashFailed' => $plugin->getAssetList()->page(['health' => 'hash-failed'], $user, 50),
            ];
        } else {
            $criteria = $this->criteria(['health' => $tab, 'sort' => $tab === 'oversized' ? 'size' : 'filename']);
            $variables += [
                'criteria' => $criteria,
                'page' => $plugin->getAssetList()->page($criteria, $user),
                'thresholds' => $plugin->getSettings()->oversizedThresholds,
            ];
        }

        return $this->renderTemplate('asset-monitor/issues/_index', $variables + ['canExport' => $this->can(AssetMonitor::PERMISSION_EXPORT)]);
    }

    public function actionExport(): Response
    {
        $type = match ($this->queryChoice('tab', self::TABS, 'missing')) {
            'unindexed' => ExportType::UNINDEXED,
            'oversized' => ExportType::OVERSIZED,
            default => ExportType::MISSING,
        };

        return $this->exportResponse($type, []);
    }

    /** Marks unindexed files to keep: they stay listed, but can't be cleaned up. */
    public function actionKeep(): Response
    {
        return $this->setStatus(IssueStatus::PROTECTED);
    }

    public function actionUnkeep(): Response
    {
        return $this->setStatus(IssueStatus::OPEN);
    }

    private function setStatus(IssueStatus $status): Response
    {
        $visible = array_map('intval', $this->plugin()->getIssues()->query(IssueType::UNINDEXED, $this->user())->select(['issues.id'])->andWhere(['issues.id' => $this->bodyIds('issueIds')])->column());

        if (count($visible) !== count($this->bodyIds('issueIds'))) {
            throw new ForbiddenHttpException();
        }

        foreach ($visible as $id) {
            $this->plugin()->getIssues()->setStatus($id, $status);
        }

        $this->plugin()->getAuditLog()->log($status === IssueStatus::PROTECTED ? 'protection.added' : 'protection.removed', 'success', Craft::t('asset-monitor', '{count, number} unindexed files marked: {status}.', ['count' => count($visible), 'status' => $status->label()]), ['issueIds' => $visible]);
        $this->setSuccessFlash(Craft::t('asset-monitor', 'Saved.'));

        return $this->redirect('asset-monitor/issues?tab=unindexed');
    }

    public function actionUnindexedPreview(): Response
    {
        try {
            $preview = $this->plugin()->getCleanup()->previewUnindexed($this->bodyIds('issueIds'), $this->user());
        } catch (CleanupException $exception) {
            $this->setFailFlash($exception->getMessage());

            return $this->redirect('asset-monitor/issues?tab=unindexed');
        }

        if (Craft::$app->has('session')) {
            Craft::$app->getSession()->set('assetmonitor.token.' . $preview['id'], $preview['token']);
        }

        return $this->redirect('asset-monitor/cleanup/' . $preview['id']);
    }

    public function actionUnindexedRun(): Response
    {
        $id = $this->bodyInt('operationId');

        try {
            $this->plugin()->getCleanup()->confirmUnindexed($id, $this->bodyText('token', 100), $this->user());
        } catch (CleanupException $exception) {
            $this->setFailFlash($exception->getMessage());

            return $this->redirect('asset-monitor/cleanup/' . $id);
        }

        return $this->redirect('asset-monitor/history/operations/' . $id);
    }
}
