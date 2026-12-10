<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\Db;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\helpers\Duplicates;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use yii\base\Component;

/**
 * Exact duplicate detection: SHA-256 of each file's content, computed only for files that share
 * their size with another file (files of a unique size can't be duplicates), streamed in 1 MB
 * pieces so no file is held in memory. A hash is kept with the size and date it was computed for,
 * and recomputed when either changes. Remote ETags are never used as hashes.
 */
class Hashes extends Component
{
    private const CHUNK = 1048576;

    /**
     * Assets whose hash is needed: same size as another asset, file found, not hashed yet.
     *
     * @param list<int>|null $volumeIds
     * @param list<int>|null $assetIds
     */
    public function candidatesQuery(?array $volumeIds, ?array $assetIds): Query
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $shared = (new Query())
            ->select(['size'])
            ->from(AssetRecord::TABLE)
            ->where(['>', 'size', 0])
            ->groupBy(['size'])
            ->having('COUNT(*) > 1');

        $query = (new Query())
            ->from(['am' => AssetRecord::TABLE])
            ->where(['am.contentHash' => null, 'am.hashError' => null, 'am.fileStatus' => FileStatus::OK->value])
            ->andWhere(['>', 'am.size', 0])
            ->andWhere(['<=', 'am.size', $settings->maxHashFileSizeMb * 1024 * 1024])
            ->andWhere(['in', 'am.size', $shared]);

        if ($assetIds !== null) {
            $query->andWhere(['am.assetId' => $assetIds ?: [0]]);
        } elseif ($volumeIds !== null) {
            $query->andWhere(['am.volumeId' => $volumeIds ?: [0]]);
        }

        if (!$settings->hashRemoteFiles) {
            $local = [];

            foreach (AssetMonitor::getInstance()->getInventory()->scannedVolumeIds() as $id) {
                $volume = AssetMonitor::getInstance()->getInventory()->volume($id);

                if ($volume !== null && AssetMonitor::getInstance()->getInventory()->isLocal($volume)) {
                    $local[] = $id;
                }
            }

            $query->andWhere(['am.volumeId' => $local ?: [0]]);
        }

        return $query;
    }

    /**
     * Hashes one batch.
     *
     * @param list<int>|null $volumeIds
     * @param list<int>|null $assetIds
     * @return array{0: int|null, 1: int, 2: list<string>} Last asset ID, how many, warnings.
     */
    public function batch(?array $volumeIds, ?array $assetIds, int $afterId, int $limit): array
    {
        $rows = $this->candidatesQuery($volumeIds, $assetIds)
            ->select(['am.assetId', 'am.size', 'am.assetDateModified'])
            ->andWhere(['>', 'am.assetId', $afterId])
            ->orderBy(['am.assetId' => SORT_ASC])
            ->limit($limit)
            ->all();
        $warnings = [];

        foreach ($rows as $row) {
            $asset = Asset::find()->id((int)$row['assetId'])->status(null)->site('*')->one();

            if ($asset === null) {
                continue;
            }

            try {
                $hash = $this->hash($asset);
                Db::update(AssetRecord::TABLE, [
                    'contentHash' => $hash,
                    'hashSize' => $row['size'],
                    'hashDateModified' => $row['assetDateModified'],
                    'hashedAt' => Db::prepareDateForDb(new DateTime()),
                    'hashError' => null,
                ], ['assetId' => $asset->id], [], false);
            } catch (\Throwable $exception) {
                $message = Inventory::safeMessage($exception);
                $warnings[] = Craft::t('asset-monitor', '{file} could not be hashed: {error}', ['file' => $asset->getFilename(), 'error' => $message]);
                Db::update(AssetRecord::TABLE, ['hashError' => mb_substr($message, 0, 255)], ['assetId' => $asset->id], [], false);
            }
        }

        return [$rows === [] ? null : (int)end($rows)['assetId'], count($rows), $warnings];
    }

    /**
     * The SHA-256 of an asset's file, read as a stream.
     *
     * @throws \RuntimeException when the file can't be read in full.
     */
    public function hash(Asset $asset): string
    {
        $volume = $asset->getVolume();
        $delay = AssetMonitor::getInstance()->getSettings()->remoteRequestDelay;

        if ($delay > 0 && !AssetMonitor::getInstance()->getInventory()->isLocal($volume)) {
            usleep($delay * 1000);
        }

        $stream = $volume->getFileStream($asset->getPath());

        return self::hashStream($stream);
    }

    /**
     * @param resource $stream Closed afterwards.
     */
    public static function hashStream($stream): string
    {
        if (!is_resource($stream)) {
            throw new \RuntimeException('The file could not be opened.');
        }

        $context = hash_init('sha256');

        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK);

                if ($chunk === false) {
                    throw new \RuntimeException('The file could not be read in full.');
                }

                hash_update($context, $chunk);
            }
        } finally {
            fclose($stream);
        }

        return hash_final($context);
    }

    /**
     * Sets the duplicate flag on exactly the assets whose hash another asset shares.
     */
    public function refreshFlags(): void
    {
        $hashes = (new Query())
            ->select(['contentHash'])
            ->from(AssetRecord::TABLE)
            ->where(['not', ['contentHash' => null]])
            ->groupBy(['contentHash'])
            ->having('COUNT(*) > 1')
            ->column();

        Db::update(AssetRecord::TABLE, ['isDuplicate' => false], ['isDuplicate' => true], [], false);

        foreach (array_chunk($hashes, 500) as $chunk) {
            Db::update(AssetRecord::TABLE, ['isDuplicate' => true], ['contentHash' => $chunk], [], false);
        }
    }

    /**
     * Duplicate groups the user may see: only members in volumes they can view count, and a group
     * needs two of them.
     *
     * @return Query Rows of contentHash, members, size, savings.
     */
    public function groupsQuery(?User $user, ?int $volumeId = null): Query
    {
        return (new Query())
            ->select(['am.contentHash', 'members' => 'COUNT(*)', 'size' => 'MAX([[am.size]])', 'savings' => '(COUNT(*) - 1) * MAX([[am.size]])'])
            ->from(['am' => AssetRecord::TABLE])
            ->innerJoin(['assets' => Table::ASSETS], '[[assets.id]] = [[am.assetId]]')
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[am.assetId]]')
            ->where(['am.isDuplicate' => true, 'elements.dateDeleted' => null])
            ->andWhere(AssetMonitor::getInstance()->getAccess()->condition($user))
            ->andFilterWhere(['am.volumeId' => $volumeId])
            ->groupBy(['am.contentHash'])
            ->having('COUNT(*) > 1');
    }

    /**
     * The members of one group the user may see, with the suggested copy to keep.
     *
     * @return array{members: list<array<string, mixed>>, primaryId: int|null, savings: int, size: int}
     */
    public function group(string $hash, ?User $user): array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            return ['members' => [], 'primaryId' => null, 'savings' => 0, 'size' => 0];
        }

        $rows = (new Query())
            ->select(['am.assetId', 'am.usageCount', 'am.liveUsageCount', 'am.usageStatus', 'am.isProtected', 'am.size', 'am.volumeId', 'elements.dateCreated'])
            ->from(['am' => AssetRecord::TABLE])
            ->innerJoin(['assets' => Table::ASSETS], '[[assets.id]] = [[am.assetId]]')
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[am.assetId]]')
            ->where(['am.contentHash' => $hash, 'elements.dateDeleted' => null])
            ->andWhere(AssetMonitor::getInstance()->getAccess()->condition($user))
            ->orderBy(['am.assetId' => SORT_ASC])
            ->limit(500)
            ->all();

        $assets = Asset::find()->id(array_column($rows, 'assetId'))->status(null)->site('*')->unique()->indexBy('id')->all();
        $members = [];

        foreach ($rows as $row) {
            $asset = $assets[(int)$row['assetId']] ?? null;

            if ($asset !== null) {
                $members[] = $row + ['asset' => $asset];
            }
        }

        $primary = Duplicates::primary(array_map(static fn(array $row): array => [
            'assetId' => (int)$row['assetId'],
            'usageCount' => (int)$row['liveUsageCount'],
            'isProtected' => (bool)$row['isProtected'],
            'dateCreated' => (string)$row['dateCreated'],
        ], $members));
        $size = (int)($members[0]['size'] ?? 0);

        return ['members' => $members, 'primaryId' => $primary, 'savings' => Duplicates::savings(count($members), $size), 'size' => $size];
    }

    /** Bytes removing every copy but one would save, over the groups the user may see. */
    public function totalSavings(?User $user): int
    {
        return (int)(new Query())->from(['groups' => $this->groupsQuery($user)])->sum('[[groups.savings]]');
    }
}
