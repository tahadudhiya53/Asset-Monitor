<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use InvalidArgumentException;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\UsageRecord;
use yii\base\Component;

/**
 * The asset lists (All Assets, Unused Assets, the issue lists) and what their filters mean.
 *
 * Filters come from the query string and are parsed strictly ({@see criteria()}): an unknown or
 * malformed value is refused, never guessed. Every list applies Craft's asset permissions in SQL
 * ({@see Access::condition()}), so totals, pages and exports agree with what the user may see.
 */
class AssetList extends Component
{
    public const SORTS = ['filename', 'size', 'dateCreated', 'dateModified', 'usageCount', 'dateScanned', 'kind'];

    public const HEALTH = ['missing', 'inaccessible', 'oversized', 'empty', 'unexpected', 'hash-failed', 'stale', 'recent', 'not-scanned', 'scan-failed'];

    /**
     * Normalised, validated filters from request parameters.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    public static function criteria(array $params): array
    {
        $criteria = [];
        $string = static function(string $name, int $max = 255) use ($params): ?string {
            $value = $params[$name] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            if (!is_string($value) || mb_strlen($value) > $max) {
                throw new InvalidArgumentException("The “{$name}” filter is not valid.");
            }

            return trim($value);
        };
        $int = static function(string $name) use ($params): ?int {
            $value = $params[$name] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            if (!is_scalar($value) || !preg_match('/^\d{1,10}$/', (string)$value)) {
                throw new InvalidArgumentException("The “{$name}” filter must be a whole number.");
            }

            return (int)$value;
        };
        $date = static function(string $name) use ($params): ?DateTime {
            $value = $params[$name] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || !($parsed = DateTime::createFromFormat('!Y-m-d', $value))) {
                throw new InvalidArgumentException("The “{$name}” filter must be a date (YYYY-MM-DD).");
            }

            return $parsed;
        };
        $choice = static function(string $name, array $allowed) use ($string): ?string {
            $value = $string($name, 64);

            if ($value !== null && !in_array($value, $allowed, true)) {
                throw new InvalidArgumentException("The “{$name}” filter is not valid.");
            }

            return $value;
        };

        $criteria['search'] = $string('search', 255);
        $criteria['volumeId'] = $int('volumeId');
        $criteria['folderId'] = $int('folderId');
        $criteria['kind'] = $string('kind', 50);
        $criteria['extension'] = $string('extension', 32);

        if ($criteria['extension'] !== null && !preg_match('/^\.?[a-z0-9]{1,16}$/i', $criteria['extension'])) {
            throw new InvalidArgumentException('The “extension” filter is not valid.');
        }

        $criteria['extension'] = $criteria['extension'] !== null ? strtolower(ltrim($criteria['extension'], '.')) : null;
        $criteria['usage'] = $choice('usage', array_map(static fn(UsageStatus $s): string => $s->value, UsageStatus::cases()));
        $criteria['sizeMin'] = $int('sizeMin');
        $criteria['sizeMax'] = $int('sizeMax');
        $criteria['createdFrom'] = $date('createdFrom');
        $criteria['createdTo'] = $date('createdTo');
        $criteria['modifiedFrom'] = $date('modifiedFrom');
        $criteria['modifiedTo'] = $date('modifiedTo');
        $criteria['protected'] = $choice('protected', ['yes', 'no']);
        $criteria['duplicate'] = $choice('duplicate', ['yes', 'no']);
        $criteria['health'] = $choice('health', self::HEALTH);
        $criteria['usedInSite'] = $int('usedInSite');
        $criteria['sort'] = $choice('sort', self::SORTS) ?? 'filename';
        $criteria['dir'] = $choice('dir', ['asc', 'desc']) ?? ($criteria['sort'] === 'filename' ? 'asc' : 'desc');
        $criteria['page'] = max(1, min(100000, $int('page') ?? 1));

        if ($criteria['kind'] !== null && !preg_match('/^[a-z]{1,50}$/', $criteria['kind'])) {
            throw new InvalidArgumentException('The “kind” filter is not valid.');
        }

        return array_filter($criteria, static fn(mixed $value): bool => $value !== null);
    }

    /**
     * Assets matching the filters that the user may see.
     *
     * @param array<string, mixed> $criteria From {@see criteria()}.
     */
    public function query(array $criteria, ?User $user): Query
    {
        $query = (new Query())
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->leftJoin(['am' => AssetRecord::TABLE], '[[am.assetId]] = [[assets.id]]')
            ->leftJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
            ->where(['elements.dateDeleted' => null])
            ->andWhere(AssetMonitor::getInstance()->getAccess()->condition($user));

        if (!empty($criteria['search'])) {
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $query->leftJoin(['es' => Table::ELEMENTS_SITES], ['and', '[[es.elementId]] = [[assets.id]]', ['es.siteId' => Craft::$app->getSites()->getPrimarySite()->id]])
                ->andWhere(['or', [$like, 'assets.filename', $criteria['search']], [$like, 'es.title', $criteria['search']], [$like, 'folders.path', $criteria['search']]]);
        }

        foreach (['volumeId' => 'assets.volumeId', 'folderId' => 'assets.folderId', 'kind' => 'assets.kind', 'extension' => 'am.extension'] as $key => $column) {
            if (isset($criteria[$key])) {
                $query->andWhere([$column => $criteria[$key]]);
            }
        }

        // Several statuses at once (set by a view, never read from the request).
        if (!empty($criteria['statuses'])) {
            $values = array_map(static fn(UsageStatus $s): string => $s->value, $criteria['statuses']);
            in_array(UsageStatus::NOT_SCANNED->value, $values, true)
                ? $query->andWhere(['or', ['am.usageStatus' => null], ['am.usageStatus' => $values]])
                : $query->andWhere(['am.usageStatus' => $values]);
        }

        if (isset($criteria['usage'])) {
            $criteria['usage'] === UsageStatus::NOT_SCANNED->value
                ? $query->andWhere(['or', ['am.usageStatus' => null], ['am.usageStatus' => UsageStatus::NOT_SCANNED->value]])
                : $query->andWhere(['am.usageStatus' => $criteria['usage']]);
        }

        if (isset($criteria['sizeMin'])) {
            $query->andWhere(['>=', 'assets.size', $criteria['sizeMin'] * 1024]);
        }

        if (isset($criteria['sizeMax'])) {
            $query->andWhere(['<=', 'assets.size', $criteria['sizeMax'] * 1024]);
        }

        foreach (['createdFrom' => ['>=', 'elements.dateCreated'], 'createdTo' => ['<', 'elements.dateCreated'], 'modifiedFrom' => ['>=', 'assets.dateModified'], 'modifiedTo' => ['<', 'assets.dateModified']] as $key => [$operator, $column]) {
            if (isset($criteria[$key])) {
                $date = clone $criteria[$key];

                if ($operator === '<') {
                    $date->modify('+1 day');
                }

                $query->andWhere([$operator, $column, Db::prepareDateForDb($date)]);
            }
        }

        if (isset($criteria['protected'])) {
            $query->andWhere($criteria['protected'] === 'yes' ? ['am.isProtected' => true] : ['or', ['am.isProtected' => false], ['am.isProtected' => null]]);
        }

        if (isset($criteria['duplicate'])) {
            $query->andWhere($criteria['duplicate'] === 'yes' ? ['am.isDuplicate' => true] : ['or', ['am.isDuplicate' => false], ['am.isDuplicate' => null]]);
        }

        if (isset($criteria['health'])) {
            $minAge = AssetMonitor::getInstance()->getSettings()->minAssetAgeDays;
            $query->andWhere(match ($criteria['health']) {
                'missing' => ['am.fileStatus' => FileStatus::MISSING->value],
                'inaccessible' => ['am.fileStatus' => [FileStatus::PERMISSION->value, FileStatus::REMOTE_ERROR->value, FileStatus::TEMPORARY->value, FileStatus::UNKNOWN->value]],
                'oversized' => ['am.isOversized' => true],
                'empty' => ['am.isEmpty' => true],
                'unexpected' => ['am.unexpectedExtension' => true],
                'hash-failed' => ['not', ['am.hashError' => null]],
                'stale' => ['am.stale' => true],
                'recent' => ['>', 'elements.dateCreated', Db::prepareDateForDb((new DateTime())->modify("-$minAge days"))],
                'not-scanned' => ['or', ['am.assetId' => null], ['am.dateScanned' => null]],
                'scan-failed' => ['am.scanFailed' => true],
                default => [],
            });
        }

        if (isset($criteria['usedInSite'])) {
            $query->andWhere(['exists', (new Query())->from(['u' => UsageRecord::TABLE])->where('[[u.assetId]] = [[assets.id]]')->andWhere(['u.sourceSiteId' => $criteria['usedInSite']])]);
        }

        return $query;
    }

    /**
     * One page of the list.
     *
     * @param array<string, mixed> $criteria
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pageCount: int, pageSize: int}
     */
    public function page(array $criteria, ?User $user, ?int $pageSize = null): array
    {
        $pageSize ??= AssetMonitor::getInstance()->getSettings()->pageSize;
        $query = $this->query($criteria, $user);
        $total = (int)(clone $query)->count('[[assets.id]]');
        $page = (int)($criteria['page'] ?? 1);
        $sortColumn = match ($criteria['sort'] ?? 'filename') {
            'size' => 'assets.size',
            'dateCreated' => 'elements.dateCreated',
            'dateModified' => 'assets.dateModified',
            'usageCount' => 'am.liveUsageCount',
            'dateScanned' => 'am.dateScanned',
            'kind' => 'assets.kind',
            default => 'assets.filename',
        };
        $dir = ($criteria['dir'] ?? 'asc') === 'desc' ? SORT_DESC : SORT_ASC;

        $rows = $query
            ->select(self::COLUMNS)
            ->orderBy([$sortColumn => $dir, 'assets.id' => SORT_ASC])
            ->offset(($page - 1) * $pageSize)
            ->limit($pageSize)
            ->all();

        return ['rows' => $this->withAssets($rows), 'total' => $total, 'page' => $page, 'pageCount' => max(1, (int)ceil($total / $pageSize)), 'pageSize' => $pageSize];
    }

    public const COLUMNS = [
        'assets.id', 'assets.filename', 'assets.kind', 'assets.size', 'assets.volumeId', 'assets.folderId', 'assets.dateModified',
        'elements.dateCreated', 'folderPath' => 'folders.path', 'am.usageStatus', 'am.reasonCode', 'am.reasonParams', 'am.usageCount',
        'am.liveUsageCount', 'am.fileStatus', 'am.isProtected', 'am.isDuplicate', 'am.isOversized', 'am.isEmpty', 'am.unexpectedExtension',
        'am.hashError', 'am.stale', 'am.dateScanned', 'am.contentHash', 'am.detectorsComplete', 'am.scanFailed', 'am.extension',
    ];

    /**
     * Rows with their Craft asset (for thumbnails and edit links), loaded in one query.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function withAssets(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $assets = Asset::find()->id(array_column($rows, 'id'))->status(null)->site('*')->unique()->indexBy('id')->all();
        $volumes = Craft::$app->getVolumes();
        $minAge = AssetMonitor::getInstance()->getSettings()->minAssetAgeDays;

        foreach ($rows as &$row) {
            $row['asset'] = $assets[(int)$row['id']] ?? null;
            $row['volume'] = $volumes->getVolumeById((int)$row['volumeId']);
            $row['usage'] = UsageStatus::tryFrom((string)($row['usageStatus'] ?? '')) ?? UsageStatus::NOT_SCANNED;
            $row['file'] = FileStatus::tryFrom((string)($row['fileStatus'] ?? '')) ?? FileStatus::NOT_CHECKED;
            $row['reason'] = Classification::reasonText($row['reasonCode'] ?? null, $row['reasonParams'] ?? null);
            $created = !empty($row['dateCreated']) ? DateTimeHelper::toDateTime($row['dateCreated']) : null;
            $row['ageDays'] = $created ? (int)floor((time() - $created->getTimestamp()) / 86400) : null;
            $row['recent'] = $row['ageDays'] !== null && $row['ageDays'] < $minAge;
        }

        return $rows;
    }

    /**
     * Folders of the volumes the user may see, for the folder filter.
     *
     * @return list<array{id: int, label: string}>
     */
    public function folderOptions(?User $user, ?int $volumeId): array
    {
        if ($volumeId === null) {
            return [];
        }

        if (!in_array($volumeId, AssetMonitor::getInstance()->getAccess()->viewableVolumeIds($user), true)) {
            return [];
        }

        return array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'label' => '/' . ($row['path'] ?? '')], (new Query())
            ->select(['id', 'path'])
            ->from(Table::VOLUMEFOLDERS)
            ->where(['volumeId' => $volumeId])
            ->orderBy(['path' => SORT_ASC])
            ->limit(1000)
            ->all());
    }

    /**
     * @return list<string>
     */
    public function extensionOptions(?User $user): array
    {
        return array_values(array_filter(array_map('strval', $this->query([], $user)->select(['am.extension'])->distinct()->orderBy(['am.extension' => SORT_ASC])->limit(300)->column())));
    }
}
