<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Queue;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\IssueStatus;
use Tahadudhiya\AssetMonitor\enums\IssueType;
use Tahadudhiya\AssetMonitor\enums\ItemResult;
use Tahadudhiya\AssetMonitor\enums\OperationType;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\helpers\Eligibility;
use Tahadudhiya\AssetMonitor\helpers\ScanFreshness;
use Tahadudhiya\AssetMonitor\helpers\Size;
use Tahadudhiya\AssetMonitor\jobs\CleanupJob;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\ScanRecord;
use yii\base\Component;

/**
 * Safe cleanup: deciding which assets may be moved to the recycle bin, the dry run, and running it.
 *
 * Every rule ({@see Eligibility}) is checked on the server from current data, twice: when the dry
 * run is made, and again for each asset immediately before it is moved, with a lock on the asset
 * held throughout. The live check reads Craft's relations, field content, user photos and the
 * stored evidence of every detector again, re-applies protection rules, the minimum age and scan
 * freshness, and checks the file and the backup location. Nothing here can be relaxed by a setting.
 * Control panel and console go through exactly the same code.
 */
class Cleanup extends Component
{
    private ?string $currentFingerprint = null;

    /**
     * Every reason an asset may not be moved to the recycle bin now; empty when it may.
     *
     * @return array{eligible: bool, blockers: array<string, string>, asset: Asset|null, size: int}
     */
    public function check(int $assetId, ?User $user, bool $liveChecks = true): array
    {
        $plugin = AssetMonitor::getInstance();
        $settings = $plugin->getSettings();
        $asset = Asset::find()->id($assetId)->status(null)->site('*')->one();
        $row = (new Query())->from(AssetRecord::TABLE)->where(['assetId' => $assetId])->one() ?: null;
        $now = new DateTime();
        $date = static fn(?string $value): ?DateTime => $value ? (DateTimeHelper::toDateTime($value) ?: null) : null;

        $fileAccessible = false;
        $fileProblem = null;
        $backupProblem = null;
        $currentUses = [];
        $protection = null;
        $sourcesChanged = false;

        if ($asset !== null && $liveChecks) {
            [$status, $error] = $plugin->getInventory()->probe($asset->getVolume(), $asset->getPath());
            $fileAccessible = $status === FileStatus::OK;
            $fileProblem = $fileAccessible ? null : Craft::t('asset-monitor', 'Its file can’t be reached ({status}), so it can’t be backed up.', ['status' => $status->label() . ($error ? ": $error" : '')]);
            $backupProblem = $plugin->getBackups()->problem((int)$asset->size);
            $currentUses = $plugin->getDetection()->currentUses($asset);
            $protection = $plugin->getProtection()->protectionFor($asset);
            $sourcesChanged = $this->sourcesChangedFor($row);
        } elseif ($asset !== null) {
            $fileAccessible = ($row['fileStatus'] ?? null) === FileStatus::OK->value;
            $protection = !empty($row['isProtected']) ? Craft::t('asset-monitor', 'a protection rule') : null;
        }

        $changed = $asset === null || $row === null || ScanFreshness::changed(
            null,
            $date($row['assetDateModified'] ?? null),
            $date($row['assetDateUpdated'] ?? null),
            null,
            $asset->dateModified,
            $asset->dateUpdated,
        );

        $blockers = Eligibility::blockers([
            'cleanupEnabled' => $settings->cleanupEnabled,
            'canDelete' => $asset !== null && $plugin->getAccess()->canDelete($asset, $user),
            'exists' => $asset !== null,
            'inRecycleBin' => $plugin->getRecycleBin()->holds($assetId),
            'usageStatus' => $row !== null ? UsageStatus::tryFrom((string)$row['usageStatus']) : null,
            'detectorsComplete' => (bool)($row['detectorsComplete'] ?? false),
            'stale' => (bool)($row['stale'] ?? true),
            'dateScanned' => $date($row['dateScanned'] ?? null),
            'maxScanAgeHours' => $settings->maxScanAgeHours,
            'changedSinceScan' => $changed,
            'currentUses' => $currentUses,
            'protection' => $protection,
            'dateCreated' => $asset?->dateCreated,
            'minAgeDays' => $settings->minAssetAgeDays,
            'fileAccessible' => $fileAccessible,
            'fileProblem' => $fileProblem,
            'backupProblem' => $backupProblem,
            'sourcesChanged' => $sourcesChanged,
            'locked' => false,
            'now' => $now,
        ]);

        return ['eligible' => $blockers === [], 'blockers' => $blockers, 'asset' => $asset, 'size' => (int)($asset->size ?? 0)];
    }

    /**
     * Whether templates or source files changed since the scan that classified the asset.
     *
     * @param array<string, mixed>|null $row
     */
    private function sourcesChangedFor(?array $row): bool
    {
        $plugin = AssetMonitor::getInstance();

        if (!$plugin->getSettings()->scanTemplates || $row === null || $row['scanId'] === null) {
            return false;
        }

        $scanned = (new Query())->select(['sourceFingerprint'])->from(ScanRecord::TABLE)->where(['id' => $row['scanId']])->scalar();

        if (!$scanned) {
            return true;
        }

        $this->currentFingerprint ??= $plugin->getSourceFiles()->fingerprint();

        return !hash_equals((string)$scanned, $this->currentFingerprint);
    }

    /**
     * Makes a dry run: checks every asset and records the result. Nothing is changed.
     *
     * @param list<int> $assetIds
     * @return array{id: int, token: string, items: list<array<string, mixed>>, eligible: int, bytes: int}
     * @throws CleanupException when there are too many assets or cleanup is off.
     */
    public function preview(array $assetIds, ?User $user, string $reason = ''): array
    {
        $plugin = AssetMonitor::getInstance();
        $settings = $plugin->getSettings();
        $assetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds))));

        if (!$settings->cleanupEnabled) {
            throw new CleanupException(Craft::t('asset-monitor', 'Cleanup is turned off in the settings.'));
        }

        if ($assetIds === []) {
            throw new CleanupException(Craft::t('asset-monitor', 'Choose at least one asset.'));
        }

        if (count($assetIds) > $settings->maxBulkCleanup) {
            throw new CleanupException(Craft::t('asset-monitor', 'At most {max, number} assets can be cleaned up at once.', ['max' => $settings->maxBulkCleanup]));
        }

        $plugin->getRecycleBin()->recover();
        $items = [];
        $bytes = 0;
        $eligible = 0;

        foreach ($assetIds as $assetId) {
            $check = $this->check($assetId, $user);
            $items[] = [
                'assetId' => $assetId,
                'filename' => $check['asset']?->getFilename() ?? '#' . $assetId,
                'volume' => $check['asset']?->getVolume()->name,
                'size' => $check['size'],
                'result' => $check['eligible'] ? ItemResult::ELIGIBLE->value : ItemResult::BLOCKED->value,
                'reasons' => array_values($check['blockers']),
            ];

            if ($check['eligible']) {
                $eligible++;
                $bytes += $check['size'];
            }
        }

        $preview = $plugin->getOperations()->createPreview(OperationType::CLEANUP, $assetIds, $items, $user, $reason ?: null, $bytes);
        $plugin->getAuditLog()->log('cleanup.preview', 'success', Craft::t('asset-monitor', 'Dry run: {eligible, number} of {total, number} assets could move to the recycle bin ({size}).', ['eligible' => $eligible, 'total' => count($items), 'size' => Size::format($bytes)]), ['eligible' => $eligible, 'blocked' => count($items) - $eligible], operationId: $preview['id'], bytes: $bytes, user: $user);

        return $preview + ['items' => $items, 'eligible' => $eligible, 'bytes' => $bytes];
    }

    /**
     * Confirms a dry run: claims it (once), then queues the work, or runs it now when asked (console).
     *
     * @throws CleanupException
     */
    public function confirm(int $operationId, string $token, ?User $user, bool $runNow = false): int
    {
        $claim = AssetMonitor::getInstance()->getOperations()->claim($operationId, $token, OperationType::CLEANUP, $user);

        if ($claim['error'] !== null) {
            throw new CleanupException($claim['error']);
        }

        if ($runNow) {
            $this->run($operationId);
        } else {
            Queue::push(new CleanupJob(['operationId' => $operationId]));
        }

        return $operationId;
    }

    /**
     * Runs a confirmed operation: each asset that was eligible in the dry run is locked, checked
     * again, and moved. Every item ends with a result and its reason.
     */
    public function run(int $operationId): void
    {
        $plugin = AssetMonitor::getInstance();
        $operations = $plugin->getOperations();
        $operation = $operations->get($operationId);

        if ($operation === null || $operation['status'] !== 'running') {
            return;
        }

        $user = $operation['userId'] !== null ? User::find()->id((int)$operation['userId'])->status(null)->one() : null;

        if ($operation['userId'] !== null && $user === null) {
            $operations->finish($operationId, array_map(static fn(array $item): array => ['result' => ItemResult::SKIPPED->value, 'reasons' => [Craft::t('asset-monitor', 'The person who confirmed it no longer exists.')]] + $item, $operation['items']), 0, 'User missing');

            return;
        }

        $mutex = Craft::$app->getMutex();
        $items = $operation['items'];
        $bytes = 0;
        $reason = (string)($operation['reason'] ?? '') ?: Craft::t('asset-monitor', 'Potentially unused');

        foreach ($items as $index => $item) {
            if (in_array($item['result'], [ItemResult::SUCCESS->value, ItemResult::FAILED->value, ItemResult::SKIPPED->value], true)) {
                continue;
            }

            if ($item['result'] !== ItemResult::ELIGIBLE->value) {
                $items[$index]['result'] = ItemResult::SKIPPED->value;
                $operations->progress($operationId, $items);
                continue;
            }

            $assetId = (int)$item['assetId'];
            $lock = "assetmonitor:asset:$assetId";

            if (!$mutex->acquire($lock, 2)) {
                $items[$index] = ['result' => ItemResult::SKIPPED->value, 'reasons' => [Craft::t('asset-monitor', 'Another operation is changing this asset.')]] + $item;
                $operations->progress($operationId, $items);
                continue;
            }

            try {
                // Checked again now: anything may have changed since the dry run.
                $check = $this->check($assetId, $user);

                if (!$check['eligible'] || $check['asset'] === null) {
                    $items[$index] = ['result' => ItemResult::SKIPPED->value, 'reasons' => array_values($check['blockers'])] + $item;
                    $plugin->getAuditLog()->log('cleanup.item', 'skipped', Craft::t('asset-monitor', '{file} was not moved: {reasons}', ['file' => $item['filename'], 'reasons' => implode(' ', $check['blockers'])]), assetId: $assetId, operationId: $operationId, user: $user);
                    continue;
                }

                $asset = $check['asset'];
                $volumeId = (int)$asset->volumeId;
                $recycleId = $plugin->getRecycleBin()->quarantine($asset, $reason, $operationId, $user);
                $bytes += $check['size'];
                $items[$index] = ['result' => ItemResult::SUCCESS->value, 'recycleBinId' => $recycleId, 'reasons' => []] + $item;
                $plugin->getAuditLog()->log('cleanup.item', 'success', Craft::t('asset-monitor', '{file} moved to the recycle bin.', ['file' => $item['filename']]), ['recycleBinId' => $recycleId], assetId: $assetId, volumeId: $volumeId, operationId: $operationId, bytes: $check['size'], user: $user);
            } catch (\Throwable $exception) {
                $items[$index] = ['result' => ItemResult::FAILED->value, 'reasons' => [$exception instanceof CleanupException ? $exception->getMessage() : Craft::t('asset-monitor', 'An error stopped it: {error}', ['error' => Inventory::safeMessage($exception)])]] + $item;
                $plugin->getAuditLog()->log('cleanup.item', 'failed', Craft::t('asset-monitor', '{file} could not be moved: {error}', ['file' => $item['filename'], 'error' => Inventory::safeMessage($exception)]), assetId: $assetId, operationId: $operationId, user: $user);
                Craft::error("Asset Monitor cleanup of asset $assetId failed: " . $exception->getMessage(), __METHOD__);
            } finally {
                $mutex->release($lock);
                $operations->progress($operationId, $items);
            }
        }

        $status = $operations->finish($operationId, $items, $bytes);
        $succeeded = count(array_filter($items, static fn(array $item): bool => $item['result'] === ItemResult::SUCCESS->value));
        $plugin->getAuditLog()->log('cleanup.completed', $status->value, Craft::t('asset-monitor', 'Cleanup {status}: {count, number} moved to the recycle bin ({size}).', ['status' => strtolower($status->label()), 'count' => $succeeded, 'size' => Size::format($bytes)]), operationId: $operationId, bytes: $bytes, user: $user);

        try {
            $plugin->getReports()->cleanupFinished($operationId);
        } catch (\Throwable $exception) {
            Craft::error('Asset Monitor could not send the cleanup summary: ' . $exception->getMessage(), __METHOD__);
        }
    }

    /**
     * Dry run of removing unindexed files: they have no asset, so nothing in Craft refers to them,
     * but they may still be linked from outside. Only open (not kept) files, in volumes the user may
     * delete from.
     *
     * @param list<int> $issueIds
     * @return array{id: int, token: string, items: list<array<string, mixed>>, eligible: int, bytes: int}
     */
    public function previewUnindexed(array $issueIds, ?User $user): array
    {
        $plugin = AssetMonitor::getInstance();
        $settings = $plugin->getSettings();
        $issueIds = array_values(array_unique(array_filter(array_map('intval', $issueIds))));

        if (!$settings->cleanupEnabled) {
            throw new CleanupException(Craft::t('asset-monitor', 'Cleanup is turned off in the settings.'));
        }

        if ($issueIds === [] || count($issueIds) > $settings->maxBulkCleanup) {
            throw new CleanupException(Craft::t('asset-monitor', 'Choose between 1 and {max, number} files.', ['max' => $settings->maxBulkCleanup]));
        }

        $items = [];
        $bytes = 0;
        $eligible = 0;

        foreach ($issueIds as $id) {
            $issue = $plugin->getIssues()->get($id);
            $reasons = [];
            $volume = $issue !== null ? $plugin->getInventory()->volume((int)$issue['volumeId']) : null;

            if ($issue === null || $issue['type'] !== IssueType::UNINDEXED->value) {
                $reasons[] = Craft::t('asset-monitor', 'The file is not on the list of unindexed files.');
            } elseif ($issue['status'] !== IssueStatus::OPEN->value) {
                $reasons[] = Craft::t('asset-monitor', 'The file was marked to keep, or was already removed.');
            } elseif ($volume === null) {
                $reasons[] = Craft::t('asset-monitor', 'The volume no longer exists.');
            } elseif ($user !== null && !$user->admin && !$user->can("deleteAssets:$volume->uid")) {
                $reasons[] = Craft::t('asset-monitor', 'You don’t have permission to delete files in this volume.');
            } else {
                $indexed = (new Query())->from(['assets' => \craft\db\Table::ASSETS])
                    ->innerJoin(['folders' => \craft\db\Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
                    ->where(['assets.volumeId' => $volume->id, 'assets.filename' => basename((string)$issue['path'])])
                    ->andWhere(['folders.path' => dirname((string)$issue['path']) === '.' ? [null, ''] : dirname((string)$issue['path']) . '/'])
                    ->exists();

                if ($indexed) {
                    $reasons[] = Craft::t('asset-monitor', 'An asset now uses this file.');
                }

                $problem = $plugin->getBackups()->problem((int)$issue['size']);

                if ($problem !== null) {
                    $reasons[] = $problem;
                }
            }

            $items[] = ['issueId' => $id, 'filename' => (string)($issue['path'] ?? '#' . $id), 'volume' => $volume?->name, 'size' => (int)($issue['size'] ?? 0), 'result' => $reasons === [] ? ItemResult::ELIGIBLE->value : ItemResult::BLOCKED->value, 'reasons' => $reasons];

            if ($reasons === []) {
                $eligible++;
                $bytes += (int)$issue['size'];
            }
        }

        $preview = $plugin->getOperations()->createPreview(OperationType::UNINDEXED_CLEANUP, $issueIds, $items, $user, null, $bytes);

        return $preview + ['items' => $items, 'eligible' => $eligible, 'bytes' => $bytes];
    }

    /**
     * Runs a confirmed unindexed-file dry run.
     *
     * @throws CleanupException
     */
    public function confirmUnindexed(int $operationId, string $token, ?User $user): void
    {
        $plugin = AssetMonitor::getInstance();
        $claim = $plugin->getOperations()->claim($operationId, $token, OperationType::UNINDEXED_CLEANUP, $user);

        if ($claim['error'] !== null) {
            throw new CleanupException($claim['error']);
        }

        $items = $claim['operation']['items'];
        $bytes = 0;

        foreach ($items as $index => $item) {
            if ($item['result'] !== ItemResult::ELIGIBLE->value) {
                $items[$index]['result'] = ItemResult::SKIPPED->value;
                continue;
            }

            $issue = $plugin->getIssues()->get((int)$item['issueId']);
            $volume = $issue !== null ? $plugin->getInventory()->volume((int)$issue['volumeId']) : null;

            try {
                if ($issue === null || $volume === null || $issue['status'] !== IssueStatus::OPEN->value) {
                    throw new CleanupException(Craft::t('asset-monitor', 'The file is no longer on the list.'));
                }

                $recycleId = $plugin->getRecycleBin()->quarantineFile($volume, (string)$issue['path'], Craft::t('asset-monitor', 'Unindexed file'), $operationId, $user);
                $plugin->getIssues()->setStatus((int)$issue['id'], IssueStatus::REMOVED);
                $bytes += (int)$issue['size'];
                $items[$index] = ['result' => ItemResult::SUCCESS->value, 'recycleBinId' => $recycleId, 'reasons' => []] + $item;
                $plugin->getAuditLog()->log('unindexed.removed', 'success', Craft::t('asset-monitor', 'Unindexed file {file} moved to the recycle bin.', ['file' => $issue['path']]), ['recycleBinId' => $recycleId], volumeId: (int)$volume->id, operationId: $operationId, bytes: (int)$issue['size'], user: $user);
            } catch (\Throwable $exception) {
                $items[$index] = ['result' => ItemResult::FAILED->value, 'reasons' => [$exception->getMessage()]] + $item;
            }
        }

        $plugin->getOperations()->finish($operationId, $items, $bytes);
    }

    /**
     * IDs of potentially unused assets the user may see, for "select everything matching".
     *
     * @return list<int>
     */
    public function candidateIds(?User $user, int $limit): array
    {
        return array_map('intval', AssetMonitor::getInstance()->getAssetList()->query(['usage' => UsageStatus::UNUSED->value, 'protected' => 'no'], $user)
            ->select(['assets.id'])
            ->limit($limit)
            ->column());
    }
}
