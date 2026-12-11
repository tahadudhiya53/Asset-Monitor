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
use Tahadudhiya\AssetMonitor\services\Navigation;
use Tahadudhiya\AssetMonitor\services\PageData;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Assets: one list with views (by usage status, duplicates, issues, protected), the asset page
 * (the only place usage evidence is shown), and the bulk actions on selected assets.
 */
class AssetsController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_ASSETS,
            'view' => AssetMonitor::PERMISSION_ASSETS,
            'bulk' => AssetMonitor::PERMISSION_ASSETS,
        ];
    }

    protected function postActions(): array
    {
        return ['bulk'];
    }

    public function actionIndex(): Response
    {
        $user = $this->user();
        $navigation = $this->plugin()->getNavigation();
        $pages = $this->plugin()->getPageData();
        $view = $navigation->currentTab(Navigation::ASSETS, $this->queryChoice('view', array_keys($navigation->sections()[Navigation::ASSETS]['tabs'])), $user) ?? 'all';
        $pageSize = $this->plugin()->getSettings()->pageSize;
        $page = (int)$this->queryInt('page', 1);
        $variables = [
            'assetView' => $view, // Not 'view': that would hide Craft's own view object in templates.
            'tabs' => $this->tabsWithCounts($navigation->tabs(Navigation::ASSETS, $user), $pages->viewCounts($user)),
        ];

        if ($view === 'duplicates') {
            $volumeId = $this->queryInt('volumeId');

            return $this->renderTemplate('asset-monitor/assets/_index', $variables + $pages->duplicates($user, $volumeId, $page, $pageSize) + [
                'volumeId' => $volumeId,
                'volumes' => $this->viewableVolumes(),
            ]);
        }

        if ($view === 'issues') {
            $issue = $this->queryChoice('issue', PageData::ISSUE_VIEWS, 'missing');
            $criteria = $this->criteria(['view' => null, 'issue' => null]);

            return $this->renderTemplate('asset-monitor/assets/_index', $variables + $this->listVariables($criteria) + $pages->issues($issue, $user, $criteria, $page, $pageSize) + [
                'canKeep' => $this->can(AssetMonitor::PERMISSION_PROTECT),
                'canRecycle' => $this->can(AssetMonitor::PERMISSION_RECYCLE) && $this->plugin()->getSettings()->cleanupEnabled,
            ]);
        }

        $criteria = $this->criteria(['view' => null]);
        $query = $criteria + ['statuses' => PageData::STATUS_VIEWS[$view] ?? []];

        if ($view === 'protected') {
            $query['protected'] = 'yes';
        }

        return $this->renderTemplate('asset-monitor/assets/_index', $variables + $this->listVariables($criteria) + [
            'page' => $this->plugin()->getAssetList()->page($query, $user),
        ]);
    }

    /**
     * Tab labels with how many assets each holds.
     *
     * @param array<string, array{label: string, url: string}> $tabs
     * @param array<string, int> $counts
     * @return array<string, array{label: string, url: string}>
     */
    private function tabsWithCounts(array $tabs, array $counts): array
    {
        foreach ($tabs as $key => &$tab) {
            if (isset($counts[$key])) {
                $tab['label'] .= ' (' . Craft::$app->getFormatter()->asInteger($counts[$key]) . ')';
            }
        }

        return $tabs;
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
}
