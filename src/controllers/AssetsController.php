<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use Tahadudhiya\AssetMonitor\enums\ExternalUse;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\errors\ScanInProgressException;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\ScanRecord;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/** All Assets, the asset page, and the bulk actions on assets. */
class AssetsController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_ASSETS,
            'view' => AssetMonitor::PERMISSION_ASSETS,
            'bulk' => AssetMonitor::PERMISSION_ASSETS,
            'export' => [AssetMonitor::PERMISSION_ASSETS, AssetMonitor::PERMISSION_EXPORT],
        ];
    }

    protected function postActions(): array
    {
        return ['bulk'];
    }

    public function actionIndex(): Response
    {
        $criteria = $this->criteria();
        $user = $this->user();

        return $this->renderTemplate('asset-monitor/assets/_index', $this->listVariables($criteria) + [
            'page' => $this->plugin()->getAssetList()->page($criteria, $user),
        ]);
    }

    public function actionView(int $assetId): Response
    {
        $user = $this->user();
        $asset = Asset::find()->id($assetId)->status(null)->site('*')->one();

        if ($asset === null) {
            throw new NotFoundHttpException();
        }

        if (!$this->plugin()->getAccess()->canView($asset, $user)) {
            throw new ForbiddenHttpException();
        }

        $plugin = $this->plugin();
        $row = $plugin->getAssetList()->withAssets($plugin->getAssetList()->query([], $user)->select(\Tahadudhiya\AssetMonitor\services\AssetList::COLUMNS)->andWhere(['assets.id' => $assetId])->all())[0] ?? null;
        $record = (new Query())->from(AssetRecord::TABLE)->where(['assetId' => $assetId])->one() ?: null;
        $scan = $record && $record['scanId'] ? $plugin->getScans()->get((int)$record['scanId']) : null;
        $duplicates = $record && $record['contentHash'] && $record['isDuplicate'] && $this->can(AssetMonitor::PERMISSION_DUPLICATES) ? $plugin->getHashes()->group((string)$record['contentHash'], $user) : null;
        $eligibility = $this->can(AssetMonitor::PERMISSION_RECYCLE) && ($row['usage'] ?? null) === UsageStatus::UNUSED ? $plugin->getCleanup()->check($assetId, $user, false) : null;

        return $this->renderTemplate('asset-monitor/assets/_view', [
            'asset' => $asset,
            'row' => $row,
            'record' => $record,
            'scan' => $scan,
            'evidence' => $this->can(AssetMonitor::PERMISSION_USAGE) ? $plugin->getUsages()->forAsset($assetId, $user) : null,
            'protection' => $plugin->getProtection()->protectionFor($asset),
            'rules' => (new Query())->from(\Tahadudhiya\AssetMonitor\records\ProtectionRecord::TABLE)->where(['assetId' => $assetId])->all(),
            'duplicates' => $duplicates,
            'eligibility' => $eligibility,
            'scanHistory' => (new Query())->from(ScanRecord::TABLE)->where(['id' => $plugin->getAuditLog()->query(['assetId' => $assetId])->select(['scanId'])->andWhere(['not', ['scanId' => null]])->column()])->orWhere(['id' => $record['scanId'] ?? 0])->orderBy(['id' => SORT_DESC])->limit(10)->all(),
            'history' => $plugin->getAuditLog()->query(['assetId' => $assetId])->orderBy(['id' => SORT_DESC])->limit(20)->all(),
            'categories' => ExternalUse::cases(),
            'can' => [
                'scan' => $this->can(AssetMonitor::PERMISSION_RUN_SCANS),
                'protect' => $this->can(AssetMonitor::PERMISSION_PROTECT),
                'recycle' => $this->can(AssetMonitor::PERMISSION_RECYCLE),
                'edit' => Craft::$app->getElements()->canSave($asset, $user),
            ],
        ]);
    }

    /**
     * The bulk bar: rescan, protect, unprotect, export ZIP, or a cleanup dry run, for the selected
     * assets (only those the user may see).
     */
    public function actionBulk(): ?Response
    {
        $intent = $this->bodyChoice('intent', ['rescan', 'protect', 'unprotect', 'zip', 'cleanup']);
        $ids = $this->bodyIds('assetIds');
        $user = $this->user();
        $visible = array_map('intval', $this->plugin()->getAssetList()->query([], $user)->select(['assets.id'])->andWhere(['assets.id' => $ids])->column());

        if (count($visible) !== count($ids)) {
            throw new ForbiddenHttpException();
        }

        switch ($intent) {
            case 'rescan':
                $this->requirePermission(AssetMonitor::PERMISSION_RUN_SCANS);

                try {
                    $this->plugin()->getScans()->start(ScanType::ASSETS, ['assetIds' => $ids], $user);
                } catch (ScanInProgressException $exception) {
                    return $this->asFailure($exception->getMessage());
                }

                return $this->asSuccess(Craft::t('asset-monitor', 'A scan of {count, number} {count, plural, =1{asset} other{assets}} was queued.', ['count' => count($ids)]));

            case 'protect':
                $this->requirePermission(AssetMonitor::PERMISSION_PROTECT);
                $category = ExternalUse::tryFrom($this->bodyText('category', 32)) ?? ExternalUse::GENERAL;
                $expires = $this->bodyText('expiresAt', 10);
                $expiresAt = $expires !== '' ? (\DateTime::createFromFormat('!Y-m-d', $expires) ?: null) : null;

                try {
                    $added = $this->plugin()->getProtection()->protectAssets($ids, $category->value, $this->bodyText('reason') ?: null, $expiresAt, $user);
                } catch (\yii\base\InvalidArgumentException $exception) {
                    return $this->asFailure($exception->getMessage());
                }

                return $this->asSuccess(Craft::t('asset-monitor', '{count, number} {count, plural, =1{asset} other{assets}} protected.', ['count' => $added]));

            case 'unprotect':
                $this->requirePermission(AssetMonitor::PERMISSION_PROTECT);
                $removed = $this->plugin()->getProtection()->unprotectAssets($ids, $user);

                return $this->asSuccess(Craft::t('asset-monitor', '{count, number} protection {count, plural, =1{rule} other{rules}} removed. Volume, folder and pattern rules still apply.', ['count' => $removed]));

            case 'zip':
                $this->requirePermission(AssetMonitor::PERMISSION_EXPORT);

                if (count($ids) > $this->plugin()->getSettings()->maxZipFiles) {
                    return $this->asFailure(Craft::t('asset-monitor', 'At most {max, number} files can be exported at once.', ['max' => $this->plugin()->getSettings()->maxZipFiles]));
                }

                $this->plugin()->getExports()->queue(ExportType::ZIP, ['assetIds' => $ids], $user);

                return $this->asSuccess(Craft::t('asset-monitor', 'The ZIP file is being prepared. Download it from History & Reports.'));

            default:
                $this->requirePermission(AssetMonitor::PERMISSION_RECYCLE);

                try {
                    $preview = $this->plugin()->getCleanup()->preview($ids, $user, $this->bodyText('reason'));
                } catch (\Tahadudhiya\AssetMonitor\errors\CleanupException $exception) {
                    return $this->asFailure($exception->getMessage());
                }

                Craft::$app->getSession()->set('assetmonitor.token.' . $preview['id'], $preview['token']);

                return $this->redirect('asset-monitor/cleanup/' . $preview['id']);
        }
    }

    /** CSV of the list as filtered: at once when small, otherwise prepared in the queue. */
    public function actionExport(): Response
    {
        $type = ExportType::from((string)$this->queryChoice('type', array_map(static fn(ExportType $t): string => $t->value, ExportType::csvTypes()), ExportType::INVENTORY->value));
        $criteria = $this->criteria();
        unset($criteria['page'], $criteria['sort'], $criteria['dir']);

        return $this->exportResponse($type, $criteria);
    }
}
