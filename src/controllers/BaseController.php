<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use InvalidArgumentException;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\services\AssetList;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

/**
 * What every Asset Monitor controller shares: each action is a control panel request that needs
 * Asset Monitor's permission for it ({@see permissions()}), state changes are POST-only (Craft
 * validates their CSRF token), and input is read strictly — malformed values are refused, never
 * coerced.
 */
abstract class BaseController extends Controller
{
    /** A positive whole number that fits a database integer column. */
    private const POSITIVE_INT = '/^[1-9]\d{0,9}$/';

    /** Most IDs a bulk action accepts in one request. */
    protected const MAX_IDS = 500;

    /**
     * The permission each action needs, by action ID. An action missing here is refused.
     *
     * @return array<string, string|list<string>>
     */
    abstract protected function permissions(): array;

    /** Actions that change something: POST only. */
    protected function postActions(): array
    {
        return [];
    }

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $permissions = $this->permissions();

        if (!array_key_exists($action->id, $permissions)) {
            throw new ForbiddenHttpException();
        }

        foreach ((array)$permissions[$action->id] as $permission) {
            $this->requirePermission($permission);
        }

        if (in_array($action->id, $this->postActions(), true)) {
            $this->requirePostRequest();
        }

        return true;
    }

    protected function plugin(): AssetMonitor
    {
        return AssetMonitor::getInstance();
    }

    /**
     * @throws ForbiddenHttpException when nobody is signed in.
     */
    protected function user(): User
    {
        return static::currentUser() ?? throw new ForbiddenHttpException();
    }

    protected function can(string $permission): bool
    {
        return Craft::$app->getUser()->checkPermission($permission);
    }

    /**
     * @throws BadRequestHttpException
     */
    protected function bodyInt(string $name): int
    {
        $value = $this->request->getBodyParam($name);

        if (!is_scalar($value) || !preg_match(self::POSITIVE_INT, (string)$value)) {
            throw new BadRequestHttpException("The “{$name}” parameter must be a positive whole number.");
        }

        return (int)$value;
    }

    /**
     * Positive whole numbers from a body parameter (an array, or a comma-separated string).
     *
     * @return list<int>
     * @throws BadRequestHttpException
     */
    protected function bodyIds(string $name, bool $required = true): array
    {
        $value = $this->request->getBodyParam($name, []);
        $values = is_string($value) ? array_filter(explode(',', $value), static fn(string $v): bool => trim($v) !== '') : $value;

        if (!is_array($values)) {
            throw new BadRequestHttpException("The “{$name}” parameter must be a list of IDs.");
        }

        $ids = [];

        foreach ($values as $item) {
            if (!is_scalar($item) || !preg_match(self::POSITIVE_INT, trim((string)$item))) {
                throw new BadRequestHttpException("The “{$name}” parameter must be a list of IDs.");
            }

            $ids[] = (int)$item;
        }

        $ids = array_values(array_unique($ids));

        if ($required && $ids === []) {
            throw new BadRequestHttpException("Choose at least one item.");
        }

        if (count($ids) > self::MAX_IDS) {
            throw new BadRequestHttpException('Too many items at once.');
        }

        return $ids;
    }

    /**
     * @throws BadRequestHttpException
     */
    protected function bodyText(string $name, int $max = 2000): string
    {
        $value = $this->request->getBodyParam($name, '');

        if (!is_string($value) || mb_strlen($value) > $max) {
            throw new BadRequestHttpException("The “{$name}” parameter is not valid.");
        }

        return trim($value);
    }

    /**
     * A choice from a fixed list.
     *
     * @param list<string> $allowed
     * @throws BadRequestHttpException
     */
    protected function bodyChoice(string $name, array $allowed): string
    {
        $value = $this->request->getBodyParam($name);

        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new BadRequestHttpException("The “{$name}” parameter is not valid.");
        }

        return $value;
    }

    /**
     * @throws BadRequestHttpException
     */
    protected function queryInt(string $name, ?int $default = null): ?int
    {
        $value = $this->request->getQueryParam($name);

        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_string($value) || !preg_match(self::POSITIVE_INT, $value)) {
            throw new BadRequestHttpException("The “{$name}” parameter must be a positive whole number.");
        }

        return (int)$value;
    }

    /**
     * A choice from the query string, or the default.
     *
     * @param list<string> $allowed
     * @throws BadRequestHttpException
     */
    protected function queryChoice(string $name, array $allowed, ?string $default = null): ?string
    {
        $value = $this->request->getQueryParam($name);

        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new BadRequestHttpException("The “{$name}” parameter is not valid.");
        }

        return $value;
    }

    /**
     * A date from the query string (YYYY-MM-DD), or null.
     *
     * @throws BadRequestHttpException
     */
    protected function queryDate(string $name): ?\DateTime
    {
        $value = $this->request->getQueryParam($name);

        if ($value === null || $value === '') {
            return null;
        }

        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? \DateTime::createFromFormat('!Y-m-d', $value) : false;

        if ($date === false) {
            throw new BadRequestHttpException("The “{$name}” parameter must be a date.");
        }

        return $date;
    }

    /**
     * The asset list filters from the query string.
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     * @throws BadRequestHttpException
     */
    protected function criteria(array $override = []): array
    {
        try {
            return AssetList::criteria($override + $this->request->getQueryParams());
        } catch (InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Volumes the user may see, for filters.
     *
     * @return list<\craft\models\Volume>
     */
    protected function viewableVolumes(): array
    {
        $ids = $this->plugin()->getAccess()->viewableVolumeIds($this->user());

        return array_values(array_filter(Craft::$app->getVolumes()->getAllVolumes(), static fn($volume): bool => in_array((int)$volume->id, $ids, true)));
    }

    /**
     * A CSV export as a response: downloaded at once when small, otherwise prepared in the queue
     * (the user is sent to History & Reports, where it appears when ready).
     *
     * @param array<string, mixed> $filters
     */
    protected function exportResponse(\Tahadudhiya\AssetMonitor\enums\ExportType $type, array $filters): \yii\web\Response
    {
        $exports = $this->plugin()->getExports();
        $user = $this->user();

        if ($exports->count($type, $filters, $user) > $this->plugin()->getSettings()->directExportRows) {
            $exports->queue($type, $filters, $user);
            $this->setSuccessFlash(Craft::t('asset-monitor', 'The export is large, so it is being prepared. It will be listed here when ready.'));

            return $this->redirect('asset-monitor/history?tab=reports');
        }

        $stream = fopen('php://temp', 'w+b');
        $rows = $exports->writeCsv($type, $filters, $user, $stream);
        rewind($stream);
        $this->plugin()->getAuditLog()->log('export', 'success', Craft::t('asset-monitor', '{type} exported ({count, number} rows).', ['type' => $type->label(), 'count' => $rows]), ['type' => $type->value], user: $user);

        return $this->response->sendStreamAsFile($stream, 'asset-monitor-' . $type->value . '-' . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    /**
     * What every asset list page needs besides its rows: filter options and what the user may do.
     *
     * @param array<string, mixed> $criteria
     * @return array<string, mixed>
     */
    protected function listVariables(array $criteria): array
    {
        $user = $this->user();

        return [
            'criteria' => $criteria,
            'volumes' => $this->viewableVolumes(),
            'folders' => $this->plugin()->getAssetList()->folderOptions($user, $criteria['volumeId'] ?? null),
            'extensions' => $this->plugin()->getAssetList()->extensionOptions($user),
            'kinds' => \craft\helpers\Assets::getFileKinds(),
            'sites' => Craft::$app->getSites()->getAllSites(),
            'categories' => \Tahadudhiya\AssetMonitor\enums\ExternalUse::cases(),
            'usageStatuses' => \Tahadudhiya\AssetMonitor\enums\UsageStatus::ordered(),
            'can' => [
                'scan' => $this->can(AssetMonitor::PERMISSION_RUN_SCANS),
                'protect' => $this->can(AssetMonitor::PERMISSION_PROTECT),
                'export' => $this->can(AssetMonitor::PERMISSION_EXPORT),
                'recycle' => $this->can(AssetMonitor::PERMISSION_RECYCLE) && $this->plugin()->getSettings()->cleanupEnabled,
                'usage' => $this->can(AssetMonitor::PERMISSION_USAGE),
            ],
        ];
    }

    /** Pagination numbers for a query's total. */
    protected function pageInfo(int $total, int $page, int $pageSize): array
    {
        return ['total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'pageCount' => max(1, (int)ceil($total / max(1, $pageSize)))];
    }
}
