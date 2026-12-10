<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\errors\ScanInProgressException;
use yii\base\InvalidArgumentException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/** Starting and cancelling scans. The scans themselves run in Craft's queue. */
class ScanController extends BaseController
{
    protected function permissions(): array
    {
        return ['start' => AssetMonitor::PERMISSION_RUN_SCANS, 'cancel' => AssetMonitor::PERMISSION_CANCEL_SCANS];
    }

    protected function postActions(): array
    {
        return ['start', 'cancel'];
    }

    public function actionStart(): ?Response
    {
        $type = ScanType::from($this->bodyChoice('type', [ScanType::FULL->value, ScanType::INCREMENTAL->value, ScanType::VOLUME->value, ScanType::ASSETS->value, ScanType::FRONTEND->value]));
        $scope = [];

        if ($type === ScanType::VOLUME) {
            $scope['volumeIds'] = $this->bodyIds('volumeIds');

            // Only volumes the user may see.
            if (array_diff($scope['volumeIds'], $this->plugin()->getAccess()->viewableVolumeIds($this->user())) !== []) {
                throw new ForbiddenHttpException();
            }
        }

        if ($type === ScanType::ASSETS) {
            $ids = $this->bodyIds('assetIds');
            $visible = $this->plugin()->getAssetList()->query([], $this->user())->select(['assets.id'])->andWhere(['assets.id' => $ids])->column();

            if (count($visible) !== count($ids)) {
                throw new ForbiddenHttpException();
            }

            $scope['assetIds'] = $ids;
        }

        try {
            $scan = $this->plugin()->getScans()->start($type, $scope, $this->user());
        } catch (ScanInProgressException|InvalidArgumentException $exception) {
            return $this->asFailure($exception->getMessage());
        }

        return $this->asSuccess(Craft::t('asset-monitor', '{type} queued. You can keep working meanwhile.', ['type' => $scan->type->label()]), ['scan' => $scan->toArray()]);
    }

    public function actionCancel(): ?Response
    {
        $scans = $this->plugin()->getScans();
        $id = $this->bodyInt('scanId');

        if (!$scans->cancel($id, $this->user())) {
            return $this->asFailure(Craft::t('asset-monitor', 'That scan isn’t running.'));
        }

        return $this->asSuccess(Craft::t('asset-monitor', 'Scan cancelled. Assets it had started on will be scanned again next time.'));
    }
}
