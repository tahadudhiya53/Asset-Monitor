<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/** One duplicate group and its consolidation. (The groups are listed in Assets → Duplicates.) */
class DuplicatesController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'group' => AssetMonitor::PERMISSION_DUPLICATES,
            'preview' => [AssetMonitor::PERMISSION_DUPLICATES, AssetMonitor::PERMISSION_CONSOLIDATE],
            'consolidate' => [AssetMonitor::PERMISSION_DUPLICATES, AssetMonitor::PERMISSION_CONSOLIDATE],
        ];
    }

    protected function postActions(): array
    {
        return ['preview', 'consolidate'];
    }

    public function actionGroup(string $hash): Response
    {
        $group = $this->plugin()->getHashes()->group($hash, $this->user());

        if (count($group['members']) < 2) {
            throw new NotFoundHttpException();
        }

        return $this->renderTemplate('asset-monitor/duplicates/_group', [
            'hash' => $hash,
            'group' => $group,
            'preview' => null,
            'canConsolidate' => $this->can(AssetMonitor::PERMISSION_CONSOLIDATE),
        ]);
    }

    /** Dry run of a consolidation: what would change, and what stops it. Changes nothing. */
    public function actionPreview(): Response
    {
        $hash = $this->bodyText('hash', 64);

        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            throw new \yii\web\BadRequestHttpException('Invalid group.');
        }

        $group = $this->plugin()->getHashes()->group($hash, $this->user());

        try {
            $preview = $this->plugin()->getConsolidation()->preview($hash, $this->bodyInt('primaryId'), $this->bodyIds('duplicateIds'), $this->user());
        } catch (CleanupException $exception) {
            $this->setFailFlash($exception->getMessage());

            return $this->redirect('asset-monitor/assets/duplicates/' . $hash);
        }

        return $this->renderTemplate('asset-monitor/duplicates/_group', [
            'hash' => $hash,
            'group' => $group,
            'preview' => $preview,
            'canConsolidate' => true,
        ]);
    }

    public function actionConsolidate(): Response
    {
        try {
            $items = $this->plugin()->getConsolidation()->run($this->bodyInt('operationId'), $this->bodyText('token', 100), $this->user());
        } catch (CleanupException $exception) {
            $this->setFailFlash($exception->getMessage());

            return $this->redirect('asset-monitor/assets?view=duplicates');
        }

        $done = count(array_filter($items, static fn(array $item): bool => $item['result'] === 'success'));
        $this->setSuccessFlash(Craft::t('asset-monitor', 'References to {count, number} {count, plural, =1{duplicate} other{duplicates}} now point at the copy kept. Rescan them, then clean them up from Unused Assets.', ['count' => $done]));

        return $this->redirect('asset-monitor/history/operations/' . $this->bodyInt('operationId'));
    }
}
