<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\RecycleStatus;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\events\CleanupEvent;
use Tahadudhiya\AssetMonitor\helpers\Retention;
use Tahadudhiya\AssetMonitor\helpers\Size;
use Tahadudhiya\AssetMonitor\records\RecycleBinRecord;
use yii\base\Component;

/**
 * The recycle bin: the only writer of `assetmonitor_recycle_bin`.
 *
 * Craft's own trash keeps a deleted asset's element (ID, UID, field values and relations) and,
 * with `keepFileOnDelete`, lets `Elements::restoreElement()` bring it back, but it leaves the file
 * where it was: public, and still using storage. So moving an asset to the recycle bin is:
 *
 * 1. copy the file to private backup storage and verify the copy's SHA-256;
 * 2. write the manifest (status pending);
 * 3. trash the asset through Craft, keeping its file (`keepFileOnDelete`);
 * 4. delete the original file through the volume, and check it is gone;
 * 5. mark the manifest quarantined.
 *
 * A step that fails undoes the ones before it (the asset is restored, the backup removed), and the
 * manifest records why. Filesystem and database work can't share a transaction: a request that dies
 * between steps leaves a pending or restoring manifest, which {@see recover()} finishes or undoes.
 *
 * Restoring puts the file back (verified) and restores the same element through Craft, with its ID,
 * UID, field values and relations, as long as Craft still has it in its trash (Craft removes
 * trashed elements after its `softDeleteDuration`). Otherwise, or when the original path is taken,
 * the only option is restoring as a new asset: a new ID, without the old relations. Nothing
 * pretends otherwise.
 */
class RecycleBin extends Component
{
    /** @event CleanupEvent After an asset is moved to the recycle bin, restored or purged. */
    public const EVENT_AFTER_ACTION = 'afterRecycleBinAction';

    public const MODE_EXACT = 'exact';
    public const MODE_NEW = 'new';
    public const MODE_NATIVE = 'native';

    /** An in-between state older than this is considered interrupted. */
    private const INTERRUPTED_AFTER = 3600;

    /**
     * Moves one asset to the recycle bin. The caller has checked eligibility and holds its lock.
     *
     * @throws CleanupException when anything fails; whatever was done is undone first.
     */
    public function quarantine(Asset $asset, string $reason, ?int $operationId, ?User $user): int
    {
        $plugin = AssetMonitor::getInstance();
        $backups = $plugin->getBackups();
        $volume = $asset->getVolume();
        $path = $asset->getPath();

        // The original's hash, read now: the backup must match exactly what is about to be removed.
        try {
            $hash = $plugin->getHashes()->hash($asset);
        } catch (\Throwable $exception) {
            throw new CleanupException(Craft::t('asset-monitor', 'The file could not be read: {error}', ['error' => Inventory::safeMessage($exception)]), 0, $exception);
        }

        $backup = $backups->store($asset, $hash);
        $now = new DateTime();
        $settings = $plugin->getSettings();

        Db::insert(RecycleBinRecord::TABLE, [
            'assetId' => $asset->id,
            'assetUid' => $asset->uid,
            'filename' => mb_substr($asset->getFilename(), 0, 255),
            'title' => $asset->title !== null ? mb_substr((string)$asset->title, 0, 255) : null,
            'volumeId' => $volume->id,
            'volumeHandle' => $volume->handle,
            'volumeName' => $volume->name,
            'folderId' => $asset->folderId,
            'folderPath' => $asset->folderPath,
            'path' => $path,
            'kind' => $asset->kind,
            'size' => (int)$asset->size,
            'contentHash' => $hash,
            'metadata' => Json::encode($this->metadata($asset)),
            'fieldValues' => Json::encode($this->fieldValues($asset)),
            'backupLocation' => $backup['location'],
            'backupPath' => $backup['path'],
            'status' => RecycleStatus::PENDING->value,
            'reason' => mb_substr($reason, 0, 2000),
            'deletedById' => $user?->id,
            'deletedByName' => $user !== null ? mb_substr((string)($user->getName() ?: $user->username), 0, 255) : null,
            'operationId' => $operationId,
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(RecycleBinRecord::TABLE);

        // Trash the asset through Craft, keeping its file for now.
        $asset->keepFileOnDelete = true;

        try {
            $deleted = Craft::$app->getElements()->deleteElement($asset);
        } catch (\Throwable $exception) {
            $deleted = false;
            Craft::error("Asset Monitor could not trash asset $asset->id: " . $exception->getMessage(), __METHOD__);
        }

        if (!$deleted) {
            $this->undo($id, $backup, null, Craft::t('asset-monitor', 'Craft could not delete the asset.'));

            throw new CleanupException(Craft::t('asset-monitor', 'Craft could not delete the asset, so nothing was removed.'));
        }

        // Remove the original file, and check it really is gone.
        try {
            $volume->deleteFile($path);
            $gone = !$volume->fileExists($path);
        } catch (\Throwable $exception) {
            $gone = false;
            Craft::error("Asset Monitor could not delete the file of asset $asset->id: " . Inventory::safeMessage($exception), __METHOD__);
        }

        if (!$gone) {
            $this->undo($id, $backup, (int)$asset->id, Craft::t('asset-monitor', 'The original file could not be deleted.'));

            throw new CleanupException(Craft::t('asset-monitor', 'The original file could not be deleted, so the asset was put back.'));
        }

        // Another plugin can make Craft delete permanently instead of trashing: say what that means.
        $inTrash = Asset::find()->id($asset->id)->trashed()->status(null)->site('*')->exists();

        Db::update(RecycleBinRecord::TABLE, [
            'status' => RecycleStatus::QUARANTINED->value,
            'dateDeleted' => Db::prepareDateForDb($now),
            'expiresAt' => Db::prepareDateForDb(Retention::expiresAt($now, $settings->recycleRetentionDays)),
            'error' => $inTrash ? null : Craft::t('asset-monitor', 'Craft deleted the asset permanently instead of trashing it, so it can only be restored as a new asset.'),
        ], ['id' => $id]);

        $this->trigger(self::EVENT_AFTER_ACTION, new CleanupEvent(['action' => 'cleanup', 'recycleBinId' => $id, 'assetId' => (int)$asset->id, 'bytes' => (int)$asset->size]));

        return $id;
    }

    /**
     * Moves a file that has no asset (an unindexed file) to the recycle bin: verified backup, then
     * the file is deleted from the volume. Restoring puts it back at the same path.
     *
     * @throws CleanupException
     */
    public function quarantineFile(\craft\models\Volume $volume, string $path, string $reason, ?int $operationId, ?User $user): int
    {
        $backups = AssetMonitor::getInstance()->getBackups();

        try {
            $size = $volume->getFileSize($path);
            $hash = Hashes::hashStream($volume->getFileStream($path));
        } catch (\Throwable $exception) {
            throw new CleanupException(Craft::t('asset-monitor', 'The file could not be read: {error}', ['error' => Inventory::safeMessage($exception)]), 0, $exception);
        }

        $backup = $backups->storeFile($volume, $path, $hash, $size);
        $now = new DateTime();
        Db::insert(RecycleBinRecord::TABLE, [
            'assetId' => 0,
            'assetUid' => '00000000-0000-0000-0000-000000000000',
            'filename' => mb_substr(basename($path), 0, 255),
            'volumeId' => $volume->id,
            'volumeHandle' => $volume->handle,
            'volumeName' => $volume->name,
            'folderPath' => ltrim(dirname($path) === '.' ? '' : dirname($path) . '/', '/'),
            'path' => $path,
            'size' => $size,
            'contentHash' => $hash,
            'backupLocation' => $backup['location'],
            'backupPath' => $backup['path'],
            'status' => RecycleStatus::PENDING->value,
            'reason' => mb_substr($reason, 0, 2000),
            'deletedById' => $user?->id,
            'deletedByName' => $user !== null ? mb_substr((string)($user->getName() ?: $user->username), 0, 255) : null,
            'operationId' => $operationId,
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(RecycleBinRecord::TABLE);

        try {
            $volume->deleteFile($path);
            $gone = !$volume->fileExists($path);
        } catch (\Throwable) {
            $gone = false;
        }

        if (!$gone) {
            $this->undo($id, $backup, null, Craft::t('asset-monitor', 'The file could not be deleted.'));

            throw new CleanupException(Craft::t('asset-monitor', 'The file could not be deleted, so nothing was removed.'));
        }

        Db::update(RecycleBinRecord::TABLE, [
            'status' => RecycleStatus::QUARANTINED->value,
            'dateDeleted' => Db::prepareDateForDb($now),
            'expiresAt' => Db::prepareDateForDb(Retention::expiresAt($now, AssetMonitor::getInstance()->getSettings()->recycleRetentionDays)),
        ], ['id' => $id]);

        return $id;
    }

    /**
     * Undoes a move that failed part way: restores the trashed asset if it was trashed, removes
     * the backup, and records why in the manifest.
     *
     * @param array{location: string, path: string} $backup
     */
    private function undo(int $id, array $backup, ?int $trashedAssetId, string $why): void
    {
        $restored = true;

        if ($trashedAssetId !== null) {
            $restored = false;

            try {
                $trashed = Asset::find()->id($trashedAssetId)->trashed()->status(null)->site('*')->one();
                $restored = $trashed !== null && Craft::$app->getElements()->restoreElement($trashed);
            } catch (\Throwable $exception) {
                Craft::error("Asset Monitor could not put back asset $trashedAssetId: " . $exception->getMessage(), __METHOD__);
            }
        }

        // Without the asset restored, the backup is the only copy left: keep it.
        if ($restored) {
            try {
                AssetMonitor::getInstance()->getBackups()->delete($backup['location'], $backup['path']);
            } catch (\Throwable $exception) {
                Craft::warning('Asset Monitor could not remove an unneeded backup: ' . $exception->getMessage(), __METHOD__);
            }
        }

        Db::update(RecycleBinRecord::TABLE, [
            'status' => $restored ? RecycleStatus::FAILED->value : RecycleStatus::QUARANTINED->value,
            'error' => $restored ? $why : $why . ' ' . Craft::t('asset-monitor', 'The asset could not be put back automatically; its verified backup is kept in the recycle bin.'),
            'dateDeleted' => $restored ? null : Db::prepareDateForDb(new DateTime()),
            'expiresAt' => $restored ? null : Db::prepareDateForDb(Retention::expiresAt(new DateTime(), AssetMonitor::getInstance()->getSettings()->recycleRetentionDays)),
        ], ['id' => $id]);
    }

    /**
     * Whether an entry can be restored exactly (same element) now, and if not, why.
     *
     * @param array<string, mixed> $entry
     * @return array{exact: bool, new: bool, reason: string|null, until: DateTime|null}
     */
    public function restoreOptions(array $entry): array
    {
        if (($entry['status'] ?? null) !== RecycleStatus::QUARANTINED->value) {
            return ['exact' => false, 'new' => false, 'reason' => Craft::t('asset-monitor', 'Only assets in the recycle bin can be restored.'), 'until' => null];
        }

        $volume = Craft::$app->getVolumes()->getVolumeById((int)$entry['volumeId']);

        if ($volume === null) {
            return ['exact' => false, 'new' => false, 'reason' => Craft::t('asset-monitor', 'The original volume no longer exists. Download the backup instead.'), 'until' => null];
        }

        // A file that never had an asset: it goes back to its path, if that is free.
        if ((int)$entry['assetId'] === 0) {
            try {
                $taken = $volume->fileExists((string)$entry['path']);
            } catch (\Throwable $exception) {
                return ['exact' => false, 'new' => false, 'reason' => Inventory::safeMessage($exception), 'until' => null];
            }

            return $taken
                ? ['exact' => false, 'new' => false, 'reason' => Craft::t('asset-monitor', 'A file now exists at the original path.'), 'until' => null]
                : ['exact' => true, 'new' => false, 'reason' => null, 'until' => null];
        }

        $until = $entry['dateDeleted'] ? Retention::exactRestoreUntil(DateTimeHelper::toDateTime($entry['dateDeleted']) ?: new DateTime(), (int)Craft::$app->getConfig()->getGeneral()->softDeleteDuration) : null;
        $trashed = Asset::find()->id((int)$entry['assetId'])->trashed()->status(null)->site('*')->one();

        if ($trashed === null) {
            return ['exact' => false, 'new' => true, 'reason' => Craft::t('asset-monitor', 'Craft has permanently removed the trashed asset, so it can only be restored as a new asset, without its relations.'), 'until' => null];
        }

        if (Craft::$app->getAssets()->getFolderById((int)$entry['folderId']) === null) {
            return ['exact' => false, 'new' => true, 'reason' => Craft::t('asset-monitor', 'The original folder no longer exists, so it can only be restored as a new asset.'), 'until' => $until ? DateTime::createFromImmutable($until) : null];
        }

        $conflict = $this->pathConflict($entry);

        if ($conflict !== null) {
            return ['exact' => false, 'new' => true, 'reason' => $conflict, 'until' => $until ? DateTime::createFromImmutable($until) : null];
        }

        return ['exact' => true, 'new' => true, 'reason' => null, 'until' => $until ? DateTime::createFromImmutable($until) : null];
    }

    /**
     * Why the original path can't take the file back, or null.
     *
     * @param array<string, mixed> $entry
     */
    private function pathConflict(array $entry): ?string
    {
        $taken = (new Query())
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->where(['assets.folderId' => $entry['folderId'], 'assets.filename' => $entry['filename'], 'elements.dateDeleted' => null])
            ->andWhere(['not', ['assets.id' => $entry['assetId']]])
            ->exists();

        if ($taken) {
            return Craft::t('asset-monitor', 'Another asset now has the name “{filename}” in that folder.', ['filename' => $entry['filename']]);
        }

        try {
            $volume = Craft::$app->getVolumes()->getVolumeById((int)$entry['volumeId']);

            if ($volume !== null && $volume->fileExists((string)$entry['path'])) {
                $hash = Hashes::hashStream($volume->getFileStream((string)$entry['path']));

                if (!hash_equals((string)$entry['contentHash'], $hash)) {
                    return Craft::t('asset-monitor', 'A different file now has the name “{filename}” in that folder.', ['filename' => $entry['filename']]);
                }
            }
        } catch (\Throwable $exception) {
            return Craft::t('asset-monitor', 'The original location could not be checked: {error}', ['error' => Inventory::safeMessage($exception)]);
        }

        return null;
    }

    /**
     * Restores an entry: exactly (same element) or as a new asset.
     *
     * @return int The restored asset's ID.
     * @throws CleanupException
     */
    public function restore(int $id, string $mode, ?User $user): int
    {
        $mutex = Craft::$app->getMutex();
        $lock = "assetmonitor:recycle:$id";

        if (!$mutex->acquire($lock, 5)) {
            throw new CleanupException(Craft::t('asset-monitor', 'This item is being changed by another request.'));
        }

        try {
            $entry = $this->get($id) ?? throw new CleanupException(Craft::t('asset-monitor', 'The recycle bin item doesn’t exist.'));
            $options = $this->restoreOptions($entry);

            if (($mode === self::MODE_EXACT && !$options['exact']) || ($mode === self::MODE_NEW && !$options['new']) || !in_array($mode, [self::MODE_EXACT, self::MODE_NEW], true)) {
                throw new CleanupException($options['reason'] ?? Craft::t('asset-monitor', 'This item can’t be restored that way.'));
            }

            $backups = AssetMonitor::getInstance()->getBackups();

            if (!$backups->verify((string)$entry['backupLocation'], (string)$entry['backupPath'], (string)$entry['contentHash'])) {
                throw new CleanupException(Craft::t('asset-monitor', 'The backup is missing or no longer matches the original file, so it can’t be restored.'));
            }

            Db::update(RecycleBinRecord::TABLE, ['status' => RecycleStatus::RESTORING->value, 'error' => null], ['id' => $id]);

            try {
                $assetId = $mode === self::MODE_EXACT ? $this->restoreExact($entry) : $this->restoreAsNew($entry);
            } catch (\Throwable $exception) {
                Db::update(RecycleBinRecord::TABLE, ['status' => RecycleStatus::QUARANTINED->value, 'error' => mb_substr($exception->getMessage(), 0, 1000)], ['id' => $id]);

                throw $exception instanceof CleanupException ? $exception : new CleanupException($exception->getMessage(), 0, $exception);
            }

            Db::update(RecycleBinRecord::TABLE, [
                'status' => RecycleStatus::RESTORED->value,
                'restoredAt' => Db::prepareDateForDb(new DateTime()),
                'restoredById' => $user?->id,
                'restoredAssetId' => $assetId,
                'restoreMode' => $mode,
                'error' => null,
            ], ['id' => $id]);

            // The backup is no longer needed once the file is back and verified.
            try {
                $backups->delete((string)$entry['backupLocation'], (string)$entry['backupPath']);
            } catch (\Throwable $exception) {
                Craft::warning("Asset Monitor kept the backup of restored item $id: " . $exception->getMessage(), __METHOD__);
            }

            if ($assetId > 0) {
                AssetMonitor::getInstance()->getDetection()->rememberChanges([$assetId]);
            }
            $this->trigger(self::EVENT_AFTER_ACTION, new CleanupEvent(['action' => 'restore', 'recycleBinId' => $id, 'assetId' => $assetId, 'bytes' => (int)$entry['size']]));

            return $assetId;
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function restoreExact(array $entry): int
    {
        if ((int)$entry['assetId'] === 0) {
            $volume = Craft::$app->getVolumes()->getVolumeById((int)$entry['volumeId']) ?? throw new CleanupException(Craft::t('asset-monitor', 'The original volume no longer exists.'));
            $volume->writeFileFromStream((string)$entry['path'], AssetMonitor::getInstance()->getBackups()->readStream((string)$entry['backupLocation'], (string)$entry['backupPath']));

            if (!hash_equals((string)$entry['contentHash'], Hashes::hashStream($volume->getFileStream((string)$entry['path'])))) {
                $volume->deleteFile((string)$entry['path']);

                throw new CleanupException(Craft::t('asset-monitor', 'The restored file did not match the backup, so it was removed again.'));
            }

            return 0;
        }

        $asset = Asset::find()->id((int)$entry['assetId'])->trashed()->status(null)->site('*')->one() ?? throw new CleanupException(Craft::t('asset-monitor', 'The trashed asset no longer exists.'));
        $volume = $asset->getVolume();
        $path = (string)$entry['path'];
        $wrote = false;

        if (!$volume->fileExists($path)) {
            $volume->writeFileFromStream($path, AssetMonitor::getInstance()->getBackups()->readStream((string)$entry['backupLocation'], (string)$entry['backupPath']));
            $wrote = true;
        }

        if (!hash_equals((string)$entry['contentHash'], Hashes::hashStream($volume->getFileStream($path)))) {
            if ($wrote) {
                $volume->deleteFile($path);
            }

            throw new CleanupException(Craft::t('asset-monitor', 'The restored file did not match the backup, so it was removed again.'));
        }

        if (!Craft::$app->getElements()->restoreElement($asset)) {
            if ($wrote) {
                $volume->deleteFile($path);
            }

            throw new CleanupException(Craft::t('asset-monitor', 'Craft could not restore the asset.'));
        }

        return (int)$asset->id;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function restoreAsNew(array $entry): int
    {
        $volume = Craft::$app->getVolumes()->getVolumeById((int)$entry['volumeId']) ?? throw new CleanupException(Craft::t('asset-monitor', 'The original volume no longer exists.'));
        $folder = Craft::$app->getAssets()->ensureFolderByFullPathAndVolume(trim((string)$entry['folderPath'], '/'), $volume);
        $temp = AssetsHelper::tempFilePath(pathinfo((string)$entry['filename'], PATHINFO_EXTENSION));
        $stream = AssetMonitor::getInstance()->getBackups()->readStream((string)$entry['backupLocation'], (string)$entry['backupPath']);
        $target = fopen($temp, 'wb');

        try {
            if ($target === false || stream_copy_to_stream($stream, $target) === false) {
                throw new CleanupException(Craft::t('asset-monitor', 'The backup could not be copied for restoring.'));
            }
        } finally {
            if (is_resource($target)) {
                fclose($target);
            }

            fclose($stream);
        }

        $metadata = (array)(Json::decodeIfJson((string)$entry['metadata']) ?: []);
        $fieldValues = (array)(Json::decodeIfJson((string)$entry['fieldValues']) ?: []);
        $primarySiteId = (int)Craft::$app->getSites()->getPrimarySite()->id;

        $asset = new Asset();
        $asset->tempFilePath = $temp;
        $asset->setFilename((string)$entry['filename']);
        $asset->newFolderId = $folder->id;
        $asset->volumeId = $volume->id;
        $asset->avoidFilenameConflicts = true;
        $asset->title = $entry['title'] ?: null;
        $asset->alt = $metadata['alt'][$primarySiteId] ?? $metadata['alt']['*'] ?? null;
        $asset->setScenario(Asset::SCENARIO_CREATE);

        foreach ((array)($fieldValues[$primarySiteId] ?? []) as $handle => $value) {
            try {
                $asset->setFieldValue((string)$handle, $value);
            } catch (\Throwable) {
                // A field removed since: its value can't be restored.
            }
        }

        if (!Craft::$app->getElements()->saveElement($asset)) {
            // Field values that no longer validate must not keep the file from coming back.
            $asset = new Asset(['tempFilePath' => $temp, 'newFolderId' => $folder->id, 'volumeId' => $volume->id, 'avoidFilenameConflicts' => true, 'title' => $entry['title'] ?: null]);
            $asset->setFilename((string)$entry['filename']);
            $asset->setScenario(Asset::SCENARIO_CREATE);

            if (!Craft::$app->getElements()->saveElement($asset)) {
                throw new CleanupException(Craft::t('asset-monitor', 'Craft could not create the asset: {errors}', ['errors' => implode(' ', $asset->getFirstErrors())]));
            }
        }

        return (int)$asset->id;
    }

    /**
     * Craft's own Restore (from its trash) brought back an asset whose file is in the recycle bin:
     * put the file back so the asset isn't left without one.
     */
    public function afterNativeRestore(Asset $asset): void
    {
        $entry = (new Query())->from(RecycleBinRecord::TABLE)->where(['assetId' => $asset->id, 'status' => RecycleStatus::QUARANTINED->value])->orderBy(['id' => SORT_DESC])->one();

        if (!$entry) {
            return;
        }

        $volume = $asset->getVolume();
        $path = (string)$entry['path'];

        try {
            if (!$volume->fileExists($path)) {
                $volume->writeFileFromStream($path, AssetMonitor::getInstance()->getBackups()->readStream((string)$entry['backupLocation'], (string)$entry['backupPath']));
            }

            $ok = hash_equals((string)$entry['contentHash'], Hashes::hashStream($volume->getFileStream($path)));
        } catch (\Throwable $exception) {
            $ok = false;
            Craft::error("Asset Monitor could not put back the file of asset $asset->id restored from Craft's trash: " . $exception->getMessage(), __METHOD__);
        }

        Db::update(RecycleBinRecord::TABLE, [
            'status' => RecycleStatus::RESTORED->value,
            'restoredAt' => Db::prepareDateForDb(new DateTime()),
            'restoredById' => Craft::$app->getUser()->getIdentity()?->id,
            'restoredAssetId' => $asset->id,
            'restoreMode' => self::MODE_NATIVE,
            'error' => $ok ? null : Craft::t('asset-monitor', 'Restored from Craft’s trash, but the file could not be put back. Download the backup and replace the file.'),
        ], ['id' => $entry['id']]);

        if ($ok) {
            try {
                AssetMonitor::getInstance()->getBackups()->delete((string)$entry['backupLocation'], (string)$entry['backupPath']);
            } catch (\Throwable) {
            }
        }

        AssetMonitor::getInstance()->getAuditLog()->log('restore.item', $ok ? 'success' : 'failed', Craft::t('asset-monitor', '{file} was restored from Craft’s trash.', ['file' => $entry['filename']]), ['mode' => self::MODE_NATIVE], assetId: (int)$asset->id, volumeId: (int)$entry['volumeId'], bytes: (int)$entry['size']);
    }

    /**
     * Permanently deletes an entry: its backup, and the trashed asset still in Craft's trash.
     *
     * @throws CleanupException
     */
    public function purge(int $id, ?User $user): void
    {
        $mutex = Craft::$app->getMutex();
        $lock = "assetmonitor:recycle:$id";

        if (!$mutex->acquire($lock, 5)) {
            throw new CleanupException(Craft::t('asset-monitor', 'This item is being changed by another request.'));
        }

        try {
            $entry = $this->get($id) ?? throw new CleanupException(Craft::t('asset-monitor', 'The recycle bin item doesn’t exist.'));

            if ($entry['status'] !== RecycleStatus::QUARANTINED->value) {
                throw new CleanupException(Craft::t('asset-monitor', 'Only items in the recycle bin can be permanently deleted.'));
            }

            // The trashed element first: once its file is gone it must not be restored from Craft's trash.
            $trashed = (int)$entry['assetId'] > 0 ? Asset::find()->id((int)$entry['assetId'])->trashed()->status(null)->site('*')->one() : null;

            if ($trashed !== null) {
                // Never let Craft delete whatever file now sits at the old path.
                $trashed->keepFileOnDelete = true;

                if (!Craft::$app->getElements()->deleteElement($trashed, true)) {
                    throw new CleanupException(Craft::t('asset-monitor', 'Craft could not remove the trashed asset.'));
                }
            }

            AssetMonitor::getInstance()->getBackups()->delete((string)$entry['backupLocation'], (string)$entry['backupPath']);

            Db::update(RecycleBinRecord::TABLE, [
                'status' => RecycleStatus::PURGED->value,
                'purgedAt' => Db::prepareDateForDb(new DateTime()),
                'purgedById' => $user?->id,
                'fieldValues' => null,
            ], ['id' => $id]);

            $this->trigger(self::EVENT_AFTER_ACTION, new CleanupEvent(['action' => 'purge', 'recycleBinId' => $id, 'assetId' => (int)$entry['assetId'], 'bytes' => (int)$entry['size']]));
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * Finishes or undoes moves and restores a request left half done. Safe to run any time.
     *
     * @return list<string> What it did, for the log.
     */
    public function recover(): array
    {
        $before = Db::prepareDateForDb((new DateTime())->modify('-' . self::INTERRUPTED_AFTER . ' seconds'));
        $rows = (new Query())->from(RecycleBinRecord::TABLE)->where(['status' => [RecycleStatus::PENDING->value, RecycleStatus::RESTORING->value]])->andWhere(['<', 'dateUpdated', $before])->limit(100)->all();
        $done = [];

        foreach ($rows as $entry) {
            $live = Asset::find()->id((int)$entry['assetId'])->status(null)->site('*')->one();
            $trashed = $live === null ? Asset::find()->id((int)$entry['assetId'])->trashed()->status(null)->site('*')->one() : null;
            $volume = Craft::$app->getVolumes()->getVolumeById((int)$entry['volumeId']);
            $fileThere = false;

            try {
                $fileThere = $volume !== null && $volume->fileExists((string)$entry['path']);
            } catch (\Throwable) {
            }

            if ((int)$entry['assetId'] === 0) {
                // A file with no asset: wherever the file is decides.
                $pending = $entry['status'] === RecycleStatus::PENDING->value;

                if ($pending && $fileThere) {
                    $this->undo((int)$entry['id'], ['location' => (string)$entry['backupLocation'], 'path' => (string)$entry['backupPath']], null, Craft::t('asset-monitor', 'Interrupted before anything was removed.'));
                } else {
                    Db::update(RecycleBinRecord::TABLE, [
                        'status' => ($pending || !$fileThere) ? RecycleStatus::QUARANTINED->value : RecycleStatus::RESTORED->value,
                        'dateDeleted' => $entry['dateDeleted'] ?? Db::prepareDateForDb(new DateTime()),
                        'expiresAt' => $entry['expiresAt'] ?? Db::prepareDateForDb(Retention::expiresAt(new DateTime(), AssetMonitor::getInstance()->getSettings()->recycleRetentionDays)),
                    ], ['id' => $entry['id']]);
                }

                $done[] = "File {$entry['id']}: interrupted operation resolved.";
                continue;
            }

            if ($entry['status'] === RecycleStatus::PENDING->value) {
                if ($live !== null) {
                    // Interrupted before Craft trashed it: nothing was removed.
                    $this->undo((int)$entry['id'], ['location' => (string)$entry['backupLocation'], 'path' => (string)$entry['backupPath']], null, Craft::t('asset-monitor', 'Interrupted before anything was removed.'));
                    $done[] = "Item {$entry['id']}: interrupted before removal; backup removed.";
                } elseif ($trashed !== null && $fileThere) {
                    $this->undo((int)$entry['id'], ['location' => (string)$entry['backupLocation'], 'path' => (string)$entry['backupPath']], (int)$entry['assetId'], Craft::t('asset-monitor', 'Interrupted before the file was removed; the asset was put back.'));
                    $done[] = "Item {$entry['id']}: interrupted before the file was removed; asset put back.";
                } else {
                    Db::update(RecycleBinRecord::TABLE, [
                        'status' => RecycleStatus::QUARANTINED->value,
                        'dateDeleted' => Db::prepareDateForDb(new DateTime()),
                        'expiresAt' => Db::prepareDateForDb(Retention::expiresAt(new DateTime(), AssetMonitor::getInstance()->getSettings()->recycleRetentionDays)),
                        'error' => Craft::t('asset-monitor', 'Completed after an interruption.'),
                    ], ['id' => $entry['id']]);
                    $done[] = "Item {$entry['id']}: completed after an interruption.";
                }
            } else {
                if ($live !== null && $fileThere) {
                    Db::update(RecycleBinRecord::TABLE, ['status' => RecycleStatus::RESTORED->value, 'restoredAt' => Db::prepareDateForDb(new DateTime()), 'restoredAssetId' => $live->id], ['id' => $entry['id']]);
                    $done[] = "Item {$entry['id']}: restore completed after an interruption.";
                } else {
                    Db::update(RecycleBinRecord::TABLE, ['status' => RecycleStatus::QUARANTINED->value, 'error' => Craft::t('asset-monitor', 'A restore was interrupted. Try again.')], ['id' => $entry['id']]);
                    $done[] = "Item {$entry['id']}: interrupted restore rolled back.";
                }
            }
        }

        foreach ($done as $message) {
            AssetMonitor::getInstance()->getAuditLog()->log('recovery', 'success', $message);
        }

        return $done;
    }

    /**
     * Writes every manifest not yet purged next to the backups, as JSON, so backups can be found
     * and restored by hand without the plugin (after uninstalling it, say).
     *
     * @return list<string> Where the manifests were written.
     */
    public function writeManifestFile(string $why): array
    {
        $rows = (new Query())->from(RecycleBinRecord::TABLE)->where(['not', ['status' => [RecycleStatus::PURGED->value]]])->all();

        if ($rows === []) {
            return [];
        }

        $byLocation = [];

        foreach ($rows as $row) {
            $byLocation[(string)$row['backupLocation']][] = $row;
        }

        $written = [];
        $name = 'manifests/manifest-' . date('Ymd-His') . '-' . preg_replace('/[^a-z0-9-]/', '', strtolower($why)) . '.json';

        foreach ($byLocation as $location => $entries) {
            AssetMonitor::getInstance()->getBackups()->writeString($location, $name, Json::encode([
                'generator' => 'Asset Monitor for Craft CMS',
                'written' => (new DateTime())->format(DATE_ATOM),
                'reason' => $why,
                'note' => 'Each entry names the backup file (backupPath, relative to this location) and where it came from (volumeHandle, path). Files with status "quarantined" were removed from their volume; restore one by copying it back to that path, then restoring the asset from Craft’s trash if it is still there.',
                'entries' => $entries,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $written[] = $location . ':' . $name;
        }

        return $written;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array
    {
        return (new Query())->from(RecycleBinRecord::TABLE)->where(['id' => $id])->one() ?: null;
    }

    /**
     * Entries the user may see: those from volumes they can view (and from deleted volumes only for
     * admins).
     *
     * @param array{status?: string|null, volumeId?: int|null, search?: string|null} $filters
     */
    public function listQuery(?User $user, array $filters = []): Query
    {
        $query = (new Query())->from(['bin' => RecycleBinRecord::TABLE]);

        if ($user !== null && !$user->admin) {
            $query->andWhere(['bin.volumeId' => AssetMonitor::getInstance()->getAccess()->viewableVolumeIds($user) ?: [0]]);
        }

        if (!empty($filters['status'])) {
            $query->andWhere(['bin.status' => $filters['status']]);
        } else {
            $query->andWhere(['bin.status' => [RecycleStatus::QUARANTINED->value, RecycleStatus::PENDING->value, RecycleStatus::RESTORING->value, RecycleStatus::FAILED->value]]);
        }

        if (!empty($filters['volumeId'])) {
            $query->andWhere(['bin.volumeId' => $filters['volumeId']]);
        }

        if (!empty($filters['search'])) {
            $query->andWhere([Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like', 'bin.filename', $filters['search']]);
        }

        return $query;
    }

    /** Whether the user may see an entry. */
    public function userMaySee(array $entry, ?User $user): bool
    {
        return $user === null || $user->admin || in_array((int)$entry['volumeId'], AssetMonitor::getInstance()->getAccess()->viewableVolumeIds($user), true);
    }

    /**
     * Entries past their retention, waiting to be purged.
     *
     * @return list<int>
     */
    public function expiredIds(int $limit = 500): array
    {
        return array_map('intval', (new Query())
            ->select(['id'])
            ->from(RecycleBinRecord::TABLE)
            ->where(['status' => RecycleStatus::QUARANTINED->value])
            ->andWhere(['<=', 'expiresAt', Db::prepareDateForDb(new DateTime())])
            ->orderBy(['expiresAt' => SORT_ASC])
            ->limit($limit)
            ->column());
    }

    /** Whether an asset is in the recycle bin (or on its way in or out). */
    public function holds(int $assetId): bool
    {
        return (new Query())->from(RecycleBinRecord::TABLE)->where(['assetId' => $assetId, 'status' => [RecycleStatus::PENDING->value, RecycleStatus::QUARANTINED->value, RecycleStatus::RESTORING->value]])->exists();
    }

    public function describe(array $entry): string
    {
        return $entry['filename'] . ' (' . Size::format((int)$entry['size']) . ')';
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(Asset $asset): array
    {
        $alts = (new Query())->select(['siteId', 'alt'])->from(Table::ASSETS_SITES)->where(['assetId' => $asset->id])->pairs();
        $titles = (new Query())->select(['siteId', 'title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $asset->id])->pairs();

        return [
            'alt' => ($alts ?: []) + ['*' => $asset->alt],
            'titles' => $titles ?: [],
            'mimeType' => $asset->getMimeType(),
            'width' => $asset->width,
            'height' => $asset->height,
            'focalPoint' => $asset->getFocalPoint(),
            'uploaderId' => $asset->uploaderId,
            'dateCreated' => $asset->dateCreated?->format(DATE_ATOM),
            'dateModified' => $asset->dateModified?->format(DATE_ATOM),
        ];
    }

    /**
     * Custom field values per site, as Craft serializes them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fieldValues(Asset $asset): array
    {
        $values = [];

        try {
            foreach (Asset::find()->id($asset->id)->status(null)->site('*')->all() as $localized) {
                $values[(int)$localized->siteId] = $localized->getSerializedFieldValues();
            }
        } catch (\Throwable $exception) {
            Craft::warning("Asset Monitor could not keep the field values of asset $asset->id: " . $exception->getMessage(), __METHOD__);
        }

        return $values;
    }
}
