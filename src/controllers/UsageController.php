<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\ExportType;
use Tahadudhiya\AssetMonitor\enums\SourceState;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use yii\web\Response;

/** Asset Usage: every piece of evidence the detectors recorded, filterable. */
class UsageController extends BaseController
{
    protected function permissions(): array
    {
        return ['index' => AssetMonitor::PERMISSION_USAGE, 'export' => [AssetMonitor::PERMISSION_USAGE, AssetMonitor::PERMISSION_EXPORT]];
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(): array
    {
        return array_filter([
            'sourceType' => $this->queryChoice('sourceType', array_map(static fn(SourceType $t): string => $t->value, SourceType::cases())),
            'sourceState' => $this->queryChoice('sourceState', array_map(static fn(SourceState $s): string => $s->value, SourceState::cases())),
            'confidence' => $this->queryChoice('confidence', array_map(static fn(Confidence $c): string => $c->value, Confidence::cases())),
            'detector' => $this->queryChoice('detector', [...array_keys($this->plugin()->getDetection()->all()), 'frontend']),
            'siteId' => $this->queryInt('siteId'),
            'search' => is_string($search = $this->request->getQueryParam('search')) && mb_strlen($search) <= 255 ? trim($search) : null,
        ], static fn(mixed $v): bool => $v !== null && $v !== '');
    }

    public function actionIndex(): Response
    {
        $user = $this->user();
        $filters = $this->filters();
        $pageSize = $this->plugin()->getSettings()->pageSize;
        $page = $this->queryInt('page', 1);
        $query = $this->plugin()->getUsages()->listQuery($filters, $user);
        $total = (int)(clone $query)->count();
        $rows = $query->select(['usages.*', 'assets.filename', 'assets.volumeId'])->orderBy(['usages.dateUpdated' => SORT_DESC, 'usages.id' => SORT_DESC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all();
        $presented = $this->plugin()->getUsages()->present($rows, $user);

        foreach ($presented as $i => &$item) {
            $item['filename'] = $rows[$i]['filename'];
        }

        return $this->renderTemplate('asset-monitor/usage/_index', [
            'rows' => $presented,
            'pageInfo' => $this->pageInfo($total, $page, $pageSize),
            'filters' => $filters,
            'counts' => $this->plugin()->getUsages()->countsByType($user),
            'detectors' => $this->plugin()->getDetection()->all(),
            'sites' => Craft::$app->getSites()->getAllSites(),
            'canExport' => $this->can(AssetMonitor::PERMISSION_EXPORT),
        ]);
    }

    public function actionExport(): Response
    {
        return $this->exportResponse(ExportType::USAGE, $this->filters());
    }
}
