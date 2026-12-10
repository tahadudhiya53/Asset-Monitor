<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/** Duplicates: groups of identical files, one group's members, and consolidation. */
class DuplicatesController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_DUPLICATES,
            'group' => AssetMonitor::PERMISSION_DUPLICATES,
            'export' => [AssetMonitor::PERMISSION_DUPLICATES, AssetMonitor::PERMISSION_EXPORT],
            'preview' => [AssetMonitor::PERMISSION_DUPLICATES, AssetMonitor::PERMISSION_CONSOLIDATE],
            'consolidate' => [AssetMonitor::PERMISSION_DUPLICATES, AssetMonitor::PERMISSION_CONSOLIDATE],
        ];
    }

    protected function postActions(): array
    {
        return ['preview', 'consolidate'];
    }

    public function actionIndex(): Response
    {
        $user = $this->user();
        $volumeId = $this->queryInt('volumeId');
        $pageSize = $this->plugin()->getSettings()->pageSize;
        $page = $this->queryInt('page', 1);
        $query = $this->plugin()->getHashes()->groupsQuery($user, $volumeId);
        $total = (int)(new \craft\db\Query())->from(['g' => $query])->count();
        $groups = [];

        foreach ((clone $query)->orderBy(['savings' => SORT_DESC, 'am.contentHash' => SORT_ASC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all() as $row) {
            $groups[] = $row + $this->plugin()->getHashes()->group((string)$row['contentHash'], $user);
        }

        return $this->renderTemplate('asset-monitor/duplicates/_index', [
            'groups' => $groups,
            'pageInfo' => $this->pageInfo($total, $page, $pageSize),
            'volumeId' => $volumeId,
            'volumes' => $this->viewableVolumes(),
            'totalSavings' => $this->plugin()->getHashes()->totalSavings($user),
            'settings' => $this->plugin()->getSettings(),
            'canExport' => $this->can(AssetMonitor::PERMISSION_EXPORT),
        ]);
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

            return $this->redirect('asset-monitor/duplicates/' . $hash);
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

            return $this->redirect('asset-monitor/duplicates');
        }

        $done = count(array_filter($items, static fn(array $item): bool => $item['result'] === 'success'));
        $this->setSuccessFlash(Craft::t('asset-monitor', 'References to {count, number} {count, plural, =1{duplicate} other{duplicates}} now point at the copy kept. Rescan them, then clean them up from Unused Assets.', ['count' => $done]));

        return $this->redirect('asset-monitor/history/operations/' . $this->bodyInt('operationId'));
    }

    public function actionExport(): Response
    {
        return $this->exportResponse(ExportType::DUPLICATES, []);
    }
}
