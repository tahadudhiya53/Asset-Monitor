<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\fields\Assets as AssetsField;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ItemResult;
use Tahadudhiya\AssetMonitor\enums\OperationType;
use Tahadudhiya\AssetMonitor\enums\SourceState;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\records\UsageRecord;
use yii\base\Component;

/**
 * Duplicate consolidation: pointing what uses a duplicate at the copy being kept, so the
 * duplicate becomes unused and can then be cleaned up the normal way. Nothing is deleted here.
 *
 * Only references Craft can change safely are migrated: Assets field relations in current
 * content, saved through Craft (so its validation, field restrictions and revisions apply), with
 * the related assets' order kept. A duplicate referenced anywhere else (rich text, templates, the
 * website, user photos, drafts, revisions, another detector) is left alone and listed for manual
 * resolution. Never a database string replacement.
 */
class Consolidation extends Component
{
    /**
     * @param list<int> $duplicateIds
     * @return array{id: int, token: string, items: list<array<string, mixed>>, eligible: int}
     * @throws CleanupException
     */
    public function preview(string $hash, int $primaryId, array $duplicateIds, ?User $user): array
    {
        $plugin = AssetMonitor::getInstance();
        $group = $plugin->getHashes()->group($hash, $user);
        $memberIds = array_map(static fn(array $m): int => (int)$m['assetId'], $group['members']);

        if (!in_array($primaryId, $memberIds, true)) {
            throw new CleanupException(Craft::t('asset-monitor', 'Choose the copy to keep from this group.'));
        }

        $duplicateIds = array_values(array_intersect(array_map('intval', $duplicateIds), $memberIds));
        $duplicateIds = array_values(array_diff($duplicateIds, [$primaryId]));

        if ($duplicateIds === []) {
            throw new CleanupException(Craft::t('asset-monitor', 'Choose at least one duplicate to replace.'));
        }

        $primary = Asset::find()->id($primaryId)->status(null)->site('*')->one() ?? throw new CleanupException(Craft::t('asset-monitor', 'The copy to keep no longer exists.'));
        $items = [];
        $eligible = 0;

        foreach ($duplicateIds as $duplicateId) {
            $item = $this->analyse($duplicateId, $primary, $user);
            $items[] = $item;

            if ($item['result'] === ItemResult::ELIGIBLE->value) {
                $eligible++;
            }
        }

        $preview = $plugin->getOperations()->createPreview(OperationType::CONSOLIDATE, [$hash, $primaryId, ...$duplicateIds], $items, $user);

        return $preview + ['items' => $items, 'eligible' => $eligible];
    }

    /**
     * What replacing one duplicate would change, and what stops it.
     *
     * @return array<string, mixed>
     */
    private function analyse(int $duplicateId, Asset $primary, ?User $user): array
    {
        $duplicate = Asset::find()->id($duplicateId)->status(null)->site('*')->one();
        $reasons = [];
        $notes = [];
        $changes = [];

        if ($duplicate === null) {
            return ['assetId' => $duplicateId, 'filename' => '#' . $duplicateId, 'result' => ItemResult::BLOCKED->value, 'reasons' => [Craft::t('asset-monitor', 'The asset no longer exists.')], 'changes' => []];
        }

        if ($duplicate->size !== $primary->size) {
            $reasons[] = Craft::t('asset-monitor', 'It is no longer the same size as the copy to keep. Scan again.');
        }

        // References other than relations can't be changed here.
        $other = (new Query())
            ->select(['sourceType', 'n' => 'COUNT(*)'])
            ->from(UsageRecord::TABLE)
            ->where(['assetId' => $duplicateId])
            ->andWhere(['not', ['sourceType' => SourceType::RELATION->value]])
            ->groupBy(['sourceType'])
            ->pairs();

        foreach ($other as $type => $count) {
            $reasons[] = Craft::t('asset-monitor', '{count, number} {type} {count, plural, =1{reference} other{references}} must be changed by hand.', ['count' => (int)$count, 'type' => (SourceType::tryFrom((string)$type) ?? SourceType::CUSTOM)->label()]);
        }

        $relations = (new Query())
            ->select(['sourceId', 'sourceSiteId', 'fieldId'])
            ->distinct()
            ->from(Table::RELATIONS)
            ->where(['targetId' => $duplicateId])
            ->all();
        $states = AssetMonitor::getInstance()->getElementStates()->resolve(array_map(static fn(array $r): int => (int)$r['sourceId'], $relations));

        foreach ($relations as $relation) {
            $state = $states[(int)$relation['sourceId']]['state'] ?? SourceState::TRASHED;

            // Drafts, revisions and trashed content are never changed. While they reference the
            // duplicate it stays protected from cleanup, so they don't stop the live content moving.
            if ($state !== SourceState::LIVE) {
                $notes[] = Craft::t('asset-monitor', 'Drafts, revisions or trashed content that use it are left unchanged; it stays protected while they do.');
                continue;
            }

            $field = Craft::$app->getFields()->getFieldById((int)$relation['fieldId']);

            if (!$field instanceof AssetsField) {
                $reasons[] = Craft::t('asset-monitor', 'It is related through a field that isn’t an Assets field.');
                continue;
            }

            $problem = $this->fieldProblem($field, $primary);

            if ($problem !== null) {
                $reasons[] = $problem;
                continue;
            }

            $element = $this->element((int)$relation['sourceId'], $relation['sourceSiteId'] !== null ? (int)$relation['sourceSiteId'] : null);

            if ($element === null) {
                $reasons[] = Craft::t('asset-monitor', 'Content using it could not be loaded.');
                continue;
            }

            if (!AssetMonitor::getInstance()->getAccess()->canSave($element, $user)) {
                $reasons[] = Craft::t('asset-monitor', 'You can’t edit “{title}”, which uses it.', ['title' => $element->getUiLabel()]);
                continue;
            }

            $changes[] = [
                'elementId' => (int)$element->id,
                'siteId' => (int)$element->siteId,
                'fieldId' => (int)$field->id,
                'field' => $field->name,
                'title' => $element->getUiLabel(),
            ];
        }

        $reasons = array_values(array_unique($reasons));

        return [
            'assetId' => $duplicateId,
            'filename' => $duplicate->getFilename(),
            'volume' => $duplicate->getVolume()->name,
            'size' => (int)$duplicate->size,
            'result' => $reasons === [] ? ItemResult::ELIGIBLE->value : ItemResult::BLOCKED->value,
            'reasons' => $reasons,
            'notes' => array_values(array_unique($notes)),
            'changes' => $changes,
        ];
    }

    /** Why an Assets field can't hold the copy to keep, or null. */
    private function fieldProblem(AssetsField $field, Asset $primary): ?string
    {
        $volumeUid = $primary->getVolume()->uid;

        if ($field->restrictFiles && is_array($field->allowedKinds) && $field->allowedKinds !== [] && !in_array($primary->kind, $field->allowedKinds, true)) {
            return Craft::t('asset-monitor', 'The field “{field}” doesn’t allow this kind of file.', ['field' => $field->name]);
        }

        if ($field->restrictLocation) {
            $source = (string)$field->restrictedLocationSource;

            if ($source !== "volume:$volumeUid") {
                return Craft::t('asset-monitor', 'The field “{field}” only allows files from another location.', ['field' => $field->name]);
            }

            $subpath = trim((string)$field->restrictedLocationSubpath, '/');

            if ($subpath !== '' && !str_starts_with((string)$primary->folderPath, $subpath . '/')) {
                return Craft::t('asset-monitor', 'The field “{field}” only allows files from another folder.', ['field' => $field->name]);
            }
        } elseif ($field->sources !== '*' && is_array($field->sources) && !in_array("volume:$volumeUid", $field->sources, true)) {
            return Craft::t('asset-monitor', 'The field “{field}” doesn’t allow files from the volume of the copy to keep.', ['field' => $field->name]);
        }

        return null;
    }

    private function element(int $id, ?int $siteId): ?ElementInterface
    {
        $type = Craft::$app->getElements()->getElementTypeById($id);

        if ($type === null) {
            return null;
        }

        /** @var class-string<ElementInterface> $type */
        $query = $type::find()->id($id)->status(null);

        return $siteId !== null ? $query->siteId($siteId)->one() : $query->site('*')->preferSites([Craft::$app->getSites()->getPrimarySite()->id])->unique()->one();
    }

    /**
     * Runs a confirmed consolidation dry run.
     *
     * @return list<array<string, mixed>>
     * @throws CleanupException
     */
    public function run(int $operationId, string $token, ?User $user): array
    {
        $plugin = AssetMonitor::getInstance();
        $claim = $plugin->getOperations()->claim($operationId, $token, OperationType::CONSOLIDATE, $user);

        if ($claim['error'] !== null) {
            throw new CleanupException($claim['error']);
        }

        [$hash, $primaryId] = [(string)$claim['operation']['targets'][0], (int)$claim['operation']['targets'][1]];
        $primary = Asset::find()->id($primaryId)->status(null)->site('*')->one();
        $items = $claim['operation']['items'];

        foreach ($items as $index => $item) {
            if ($item['result'] !== ItemResult::ELIGIBLE->value) {
                $items[$index]['result'] = ItemResult::SKIPPED->value;
                continue;
            }

            if ($primary === null) {
                $items[$index] = ['result' => ItemResult::FAILED->value, 'reasons' => [Craft::t('asset-monitor', 'The copy to keep no longer exists.')]] + $item;
                continue;
            }

            // Checked again: anything may have changed since the dry run.
            $now = $this->analyse((int)$item['assetId'], $primary, $user);

            if ($now['result'] !== ItemResult::ELIGIBLE->value) {
                $items[$index] = ['result' => ItemResult::SKIPPED->value, 'reasons' => $now['reasons']] + $item;
                continue;
            }

            $done = [];
            $errors = [];

            foreach ($now['changes'] as $change) {
                try {
                    $done[] = $this->replace($change, (int)$item['assetId'], $primaryId);
                } catch (\Throwable $exception) {
                    $errors[] = $change['title'] . ': ' . $exception->getMessage();
                }
            }

            $items[$index] = [
                'result' => $errors === [] ? ItemResult::SUCCESS->value : ($done === [] ? ItemResult::FAILED->value : ItemResult::SKIPPED->value),
                'reasons' => $errors,
                'changes' => $done,
            ] + $item;
            $plugin->getAuditLog()->log('consolidation', $errors === [] ? 'success' : 'failed', Craft::t('asset-monitor', 'References to {file} were pointed at asset {primary} ({count, number} changed).', ['file' => $item['filename'], 'primary' => $primaryId, 'count' => count($done)]), ['primaryId' => $primaryId, 'hash' => $hash, 'changes' => $done, 'errors' => $errors], assetId: (int)$item['assetId'], operationId: $operationId, user: $user);
            $plugin->getDetection()->rememberChanges(array_merge([(int)$item['assetId'], $primaryId], array_column($done, 'elementId')));
        }

        $plugin->getOperations()->finish($operationId, $items, 0);

        return $items;
    }

    /**
     * Replaces the duplicate with the primary in one field of one element, keeping the order.
     * The values before and after are returned for the record (Craft's revision keeps the content).
     *
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function replace(array $change, int $duplicateId, int $primaryId): array
    {
        $element = $this->element((int)$change['elementId'], (int)$change['siteId']) ?? throw new CleanupException(Craft::t('asset-monitor', 'The content could not be loaded.'));
        $field = Craft::$app->getFields()->getFieldById((int)$change['fieldId']) ?? throw new CleanupException(Craft::t('asset-monitor', 'The field no longer exists.'));
        $value = $element->getFieldValue($field->handle);
        $before = $value instanceof ElementQueryInterface ? array_map('intval', (clone $value)->status(null)->ids()) : array_map(static fn($a): int => (int)$a->id, (array)$value);
        $after = [];

        foreach ($before as $id) {
            $id = $id === $duplicateId ? $primaryId : $id;

            if (!in_array($id, $after, true)) {
                $after[] = $id;
            }
        }

        if ($after === $before) {
            return $change + ['before' => $before, 'after' => $after];
        }

        $element->setFieldValue($field->handle, $after);
        // Validated as Craft validates a save of this content in the control panel.
        if ($element->enabled && $element->getEnabledForSite()) {
            $element->setScenario(\craft\base\Element::SCENARIO_LIVE);
        }

        if (!Craft::$app->getElements()->saveElement($element)) {
            throw new CleanupException(implode(' ', $element->getFirstErrors()) ?: Craft::t('asset-monitor', 'Craft could not save it.'));
        }

        return $change + ['before' => $before, 'after' => $after];
    }
}
