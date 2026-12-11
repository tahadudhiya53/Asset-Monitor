<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\IssueStatus;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Actions on unindexed files (listed in Assets → Issues): keep them, or move them to the recycle
 * bin after a dry run. Nothing is changed automatically.
 */
class IssuesController extends BaseController
{
    protected function permissions(): array
    {
        return [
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

        return $this->redirect('asset-monitor/assets?view=issues&issue=unindexed');
    }

    public function actionUnindexedPreview(): Response
    {
        try {
            $preview = $this->plugin()->getCleanup()->previewUnindexed($this->bodyIds('issueIds'), $this->user());
        } catch (CleanupException $exception) {
            $this->setFailFlash($exception->getMessage());

            return $this->redirect('asset-monitor/assets?view=issues&issue=unindexed');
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
