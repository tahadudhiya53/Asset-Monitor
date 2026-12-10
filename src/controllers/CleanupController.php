<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\OperationType;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Reviewing a cleanup dry run and confirming it. The dry run is made by the list pages' bulk bar
 * (assets) or the issues page (unindexed files); this page shows every item's eligibility and the
 * reasons, and confirming queues the work.
 */
class CleanupController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'review' => AssetMonitor::PERMISSION_RECYCLE,
            'confirm' => AssetMonitor::PERMISSION_RECYCLE,
            'status' => AssetMonitor::PERMISSION_RECYCLE,
        ];
    }

    protected function postActions(): array
    {
        return ['confirm'];
    }

    public function actionReview(int $operationId): Response
    {
        $operation = $this->ownOperation($operationId);

        return $this->renderTemplate('asset-monitor/recycle-bin/_review', [
            'operation' => $operation,
            'type' => OperationType::from((string)$operation['type']),
            // The confirmation token is only in this person's session, never in a URL.
            'token' => Craft::$app->has('session') ? Craft::$app->getSession()->get('assetmonitor.token.' . $operationId) : null,
            'settings' => $this->plugin()->getSettings(),
        ]);
    }

    public function actionConfirm(): Response
    {
        $id = $this->bodyInt('operationId');
        $this->ownOperation($id);

        try {
            $this->plugin()->getCleanup()->confirm($id, $this->bodyText('token', 100), $this->user());
        } catch (CleanupException $exception) {
            $this->setFailFlash($exception->getMessage());

            return $this->redirect('asset-monitor/cleanup/' . $id);
        }

        if (Craft::$app->has('session')) {
            Craft::$app->getSession()->remove('assetmonitor.token.' . $id);
        }
        $this->setSuccessFlash(Craft::t('asset-monitor', 'The cleanup is running. Each asset is checked again before it is moved.'));

        return $this->redirect('asset-monitor/history/operations/' . $id);
    }

    public function actionStatus(): Response
    {
        $this->requireAcceptsJson();
        $operation = $this->ownOperation((int)$this->queryInt('operationId'));

        return $this->asJson([
            'status' => $operation['status'],
            'done' => count(array_filter($operation['items'], static fn(array $item): bool => in_array($item['result'], ['success', 'failed', 'skipped'], true))),
            'total' => count($operation['items']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ownOperation(int $id): array
    {
        $operation = $this->plugin()->getOperations()->get($id) ?? throw new NotFoundHttpException();
        $user = $this->user();

        if (!$user->admin && (int)$operation['userId'] !== (int)$user->id) {
            throw new ForbiddenHttpException();
        }

        return $operation;
    }
}
