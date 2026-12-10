<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\models\Volume;
use Tahadudhiya\AssetMonitor\helpers\AssetPathResolver;
use yii\base\Component;

/**
 * Finds the assets a reference names, a batch at a time: by ID, by volume path, or by file name.
 * Trashed assets are never matched; queries are chunked so no statement grows without bound.
 */
class AssetLookup extends Component
{
    private ?AssetPathResolver $resolver = null;

    /**
     * Maps URLs to volumes by each volume's base URL. Volumes whose filesystem has no public URL
     * can't be referenced by URL.
     */
    public function resolver(): AssetPathResolver
    {
        if ($this->resolver !== null) {
            return $this->resolver;
        }

        $urls = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            try {
                $root = $this->rootUrl($volume);
            } catch (\Throwable $exception) {
                Craft::warning("Asset Monitor could not read the URL of volume $volume->handle: " . $exception->getMessage(), __METHOD__);
                continue;
            }

            if ($root !== null) {
                $urls[(int)$volume->id][] = $root;
            }
        }

        return $this->resolver = new AssetPathResolver($urls);
    }

    public function reset(): void
    {
        $this->resolver = null;
    }

    private function rootUrl(Volume $volume): ?string
    {
        $fs = $volume->getFs();

        if (!$fs->hasUrls) {
            return null;
        }

        $url = $volume->getRootUrl();

        return $url !== null && $url !== '' ? $url : null;
    }

    /**
     * Which of these IDs are assets that exist (not trashed), with their volume.
     *
     * @param list<int> $ids
     * @return array<int, int> Asset ID => volume ID.
     */
    public function existing(array $ids): array
    {
        $result = [];

        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            $rows = (new Query())
                ->select(['assets.id', 'assets.volumeId'])
                ->from(['assets' => Table::ASSETS])
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
                ->where(['assets.id' => $chunk, 'elements.dateDeleted' => null])
                ->all();

            foreach ($rows as $row) {
                $result[(int)$row['id']] = (int)$row['volumeId'];
            }
        }

        return $result;
    }

    /**
     * The assets at resolved volume paths.
     *
     * @param list<array{volumeId: int, folderPath: string, filename: string, anyExtension: bool}> $paths
     * @return array<string, list<int>> Keyed by "volumeId:folderPath:filename" (lower case) as given.
     */
    public function byPaths(array $paths): array
    {
        $result = [];
        $unique = [];

        foreach ($paths as $path) {
            $unique[self::pathKey($path)] = $path;
        }

        foreach (array_chunk($unique, 100, true) as $chunk) {
            $or = ['or'];

            foreach ($chunk as $path) {
                $filename = $path['anyExtension'] ? pathinfo($path['filename'], PATHINFO_FILENAME) . '.%' : $path['filename'];
                $or[] = [
                    'and',
                    ['assets.volumeId' => $path['volumeId']],
                    ['folders.path' => $path['folderPath'] === '' ? [null, ''] : $path['folderPath']],
                    $path['anyExtension'] ? ['like', 'assets.filename', $filename, false] : ['assets.filename' => $filename],
                ];
            }

            $rows = (new Query())
                ->select(['assets.id', 'assets.volumeId', 'assets.filename', 'path' => 'folders.path'])
                ->from(['assets' => Table::ASSETS])
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
                ->innerJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
                ->where(['elements.dateDeleted' => null])
                ->andWhere($or)
                ->all();

            foreach ($chunk as $key => $path) {
                foreach ($rows as $row) {
                    $sameName = $path['anyExtension']
                        ? strcasecmp(pathinfo((string)$row['filename'], PATHINFO_FILENAME), pathinfo($path['filename'], PATHINFO_FILENAME)) === 0
                        : strcasecmp((string)$row['filename'], $path['filename']) === 0;

                    if ((int)$row['volumeId'] === $path['volumeId'] && strcasecmp((string)($row['path'] ?? ''), $path['folderPath']) === 0 && $sameName) {
                        $result[$key][] = (int)$row['id'];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param array{volumeId: int, folderPath: string, filename: string, anyExtension?: bool} $path
     */
    public static function pathKey(array $path): string
    {
        return strtolower($path['volumeId'] . ':' . $path['folderPath'] . ':' . $path['filename'] . (!empty($path['anyExtension']) ? ':*' : ''));
    }

    /**
     * A resolved path as people read it: `volumeHandle/folder/file.jpg`.
     *
     * @param array{volumeId: int, folderPath: string, filename: string} $path
     */
    public static function describePath(array $path): string
    {
        $handle = Craft::$app->getVolumes()->getVolumeById($path['volumeId'])->handle ?? (string)$path['volumeId'];

        return $handle . '/' . $path['folderPath'] . $path['filename'];
    }

    /**
     * Assets by file name, optionally limited to volumes by handle.
     *
     * @param list<string> $filenames
     * @param list<string> $volumeHandles
     * @return array<string, list<int>> Lower-case file name => asset IDs.
     */
    public function byFilenames(array $filenames, array $volumeHandles = []): array
    {
        $result = [];
        $volumeIds = [];

        foreach ($volumeHandles as $handle) {
            $volume = Craft::$app->getVolumes()->getVolumeByHandle($handle);

            if ($volume !== null) {
                $volumeIds[] = (int)$volume->id;
            }
        }

        if ($volumeHandles !== [] && $volumeIds === []) {
            return [];
        }

        foreach (array_chunk(array_values(array_unique($filenames)), 500) as $chunk) {
            $query = (new Query())
                ->select(['assets.id', 'assets.filename'])
                ->from(['assets' => Table::ASSETS])
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
                ->where(['assets.filename' => $chunk, 'elements.dateDeleted' => null])
                ->andFilterWhere(['assets.volumeId' => $volumeIds ?: null]);

            foreach ($query->all() as $row) {
                $result[strtolower((string)$row['filename'])][] = (int)$row['id'];
            }
        }

        return $result;
    }

    /**
     * Assets whose file name matches a wildcard pattern (`*` and `?`), optionally in some volumes.
     *
     * @param list<string> $volumeHandles
     * @return list<int>
     */
    public function byPattern(string $pattern, array $volumeHandles = [], int $limit = 1000): array
    {
        $like = strtr(addcslashes($pattern, '%_\\'), ['*' => '%', '?' => '_']);
        $volumeIds = array_values(array_filter(array_map(static fn(string $handle): ?int => Craft::$app->getVolumes()->getVolumeByHandle($handle)?->id, $volumeHandles)));

        return array_map('intval', (new Query())
            ->select(['assets.id'])
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->where(['like', 'assets.filename', $like, false])
            ->andWhere(['elements.dateDeleted' => null])
            ->andFilterWhere(['assets.volumeId' => $volumeIds ?: null])
            ->limit($limit)
            ->column());
    }

    /**
     * Assets by UID.
     *
     * @param list<string> $uids
     * @return list<int>
     */
    public function byUids(array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        return array_map('intval', (new Query())
            ->select(['assets.id'])
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->where(['elements.uid' => $uids, 'elements.dateDeleted' => null])
            ->column());
    }
}
