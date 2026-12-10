<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use yii\base\Component;

/**
 * What Asset Monitor adds to Craft's own asset screens: the **Usage** column of the Assets index
 * ("Used 3 times", "Potentially unused"…) and a usage box in the asset editor's sidebar. Both read
 * the last scan's results; neither ever writes. A page of the index reads its statuses in one query.
 */
class AssetsUi extends Component
{
    public const TABLE_ATTRIBUTE = 'assetMonitorUsage';

    /** @var array<int, array<string, mixed>|false> Rows already read, by asset ID (false: not scanned). */
    private array $rows = [];

    /** Whether the current user may see usage at all. */
    public function userMayView(): bool
    {
        try {
            return Craft::$app->getUser()->checkPermission(AssetMonitor::PERMISSION_ASSETS);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The Usage column's cell for one asset. */
    public function tableAttributeHtml(Asset $asset): string
    {
        // Every asset on the same index page, in one query.
        $page = array_filter($asset->elementQueryResult ?? [$asset], static fn($element): bool => $element instanceof Asset);
        $this->load(array_map(static fn(Asset $a): int => (int)$a->id, $page ?: [$asset]));
        $row = $this->rows[(int)$asset->id] ?? false;
        $status = $row ? (UsageStatus::tryFrom((string)$row['usageStatus']) ?? UsageStatus::NOT_SCANNED) : UsageStatus::NOT_SCANNED;
        $label = self::label($status, $row ? (int)$row['liveUsageCount'] : 0);
        $title = $row ? Classification::reasonText($row['reasonCode'], $row['reasonParams']) : $status->description();

        if ($row && $row['stale']) {
            $label .= ' ' . Craft::t('asset-monitor', '(needs rescan)');
        }

        $html = Html::tag('span', Html::tag('span', '', ['class' => 'status', 'aria-hidden' => 'true']) . Html::encode($label), [
            'class' => ['status-label', $status->color()],
            'title' => $title,
            'data-asset-monitor-usage' => $status->value,
        ]);

        return Html::a($html, UrlHelper::cpUrl('asset-monitor/assets/' . $asset->id), ['title' => $title]);
    }

    /** The usage box in the asset editor's sidebar. */
    public function sidebarHtml(Asset $asset): string
    {
        $this->load([(int)$asset->id]);
        $row = $this->rows[(int)$asset->id] ?? false;
        $status = $row ? (UsageStatus::tryFrom((string)$row['usageStatus']) ?? UsageStatus::NOT_SCANNED) : UsageStatus::NOT_SCANNED;
        $reason = $row ? Classification::reasonText($row['reasonCode'], $row['reasonParams']) : $status->description();

        $content = Html::tag('div',
            Html::tag('div', Html::tag('span', '', ['class' => 'status', 'aria-hidden' => 'true']) . Html::encode(self::label($status, $row ? (int)$row['liveUsageCount'] : 0)), ['class' => ['status-label', $status->color()]]) .
            Html::tag('p', Html::encode($reason), ['class' => 'smalltext light']) .
            ($row && $row['dateScanned'] ? Html::tag('p', Html::encode(Craft::t('asset-monitor', 'Last scanned {date}', ['date' => Craft::$app->getFormatter()->asDatetime($row['dateScanned'] . ' UTC', 'short')])), ['class' => 'smalltext light']) : '') .
            Html::a(Html::encode(Craft::t('asset-monitor', 'See where it is used')), UrlHelper::cpUrl('asset-monitor/assets/' . $asset->id)),
            ['class' => 'meta read-only', 'style' => 'padding: 12px 24px; display: block;']);

        return Html::tag('fieldset', Html::tag('legend', Html::encode(Craft::t('asset-monitor', 'Usage')), ['class' => 'h6']) . $content, ['class' => 'asset-monitor-usage']);
    }

    /** "Used 3 times", "Used once", or the status's label. */
    public static function label(UsageStatus $status, int $uses): string
    {
        if ($status === UsageStatus::USED) {
            return Craft::t('asset-monitor', 'Used {count, plural, =1{once} other{# times}}', ['count' => max(1, $uses)]);
        }

        return $status->label();
    }

    /**
     * @param list<int> $assetIds
     */
    private function load(array $assetIds): void
    {
        $missing = array_values(array_filter($assetIds, fn(int $id): bool => !array_key_exists($id, $this->rows)));

        if ($missing === []) {
            return;
        }

        $rows = (new Query())
            ->select(['assetId', 'usageStatus', 'liveUsageCount', 'reasonCode', 'reasonParams', 'stale', 'dateScanned'])
            ->from(AssetRecord::TABLE)
            ->where(['assetId' => $missing])
            ->indexBy('assetId')
            ->all();

        foreach ($missing as $id) {
            $this->rows[$id] = $rows[$id] ?? false;
        }
    }

    public function reset(): void
    {
        $this->rows = [];
    }
}
