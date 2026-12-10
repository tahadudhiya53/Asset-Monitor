<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\RecycleStatus;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\services\RecycleBin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/** The recycle bin: what it holds, restoring, permanent deletion and backup downloads. */
class RecycleBinController extends BaseController
{
    protected function permissions(): array
    {
        return [
            'index' => AssetMonitor::PERMISSION_ASSETS,
            'view' => AssetMonitor::PERMISSION_ASSETS,
            'restore' => AssetMonitor::PERMISSION_RESTORE,
            'purge' => AssetMonitor::PERMISSION_PURGE,
            'download' => AssetMonitor::PERMISSION_DOWNLOAD_BACKUPS,
        ];
    }

    protected function postActions(): array
    {
        return ['restore', 'purge'];
    }

    public function actionIndex(): Response
    {
        $user = $this->user();
        $bin = $this->plugin()->getRecycleBin();
        $status = $this->queryChoice('status', array_map(static fn(RecycleStatus $s): string => $s->value, RecycleStatus::cases()));
        $search = $this->request->getQueryParam('search');
        $filters = ['status' => $status, 'volumeId' => $this->queryInt('volumeId'), 'search' => is_string($search) && mb_strlen($search) <= 255 ? trim($search) : null];
        $query = $bin->listQuery($user, $filters);
        $pageSize = $this->plugin()->getSettings()->pageSize;
        $page = $this->queryInt('page', 1);
        $total = (int)(clone $query)->count();

        return $this->renderTemplate('asset-monitor/recycle-bin/_index', [
            'items' => $query->orderBy(['bin.id' => SORT_DESC])->offset(($page - 1) * $pageSize)->limit($pageSize)->all(),
            'pageInfo' => $this->pageInfo($total, $page, $pageSize),
            'filters' => $filters,
            'statuses' => RecycleStatus::cases(),
            'volumes' => $this->viewableVolumes(),
            'totals' => $this->plugin()->getStorage()->recycleBinTotals(),
            'settings' => $this->plugin()->getSettings(),
            'softDeleteDays' => (int)floor((int)Craft::$app->getConfig()->getGeneral()->softDeleteDuration / 86400),
            'can' => [
                'restore' => $this->can(AssetMonitor::PERMISSION_RESTORE),
                'purge' => $this->can(AssetMonitor::PERMISSION_PURGE),
                'download' => $this->can(AssetMonitor::PERMISSION_DOWNLOAD_BACKUPS),
            ],
        ]);
    }

    public function actionView(int $id): Response
    {
        $entry = $this->visibleEntry($id);

        return $this->renderTemplate('asset-monitor/recycle-bin/_view', [
            'entry' => $entry,
            'options' => $this->plugin()->getRecycleBin()->restoreOptions($entry),
            'metadata' => (array)(\craft\helpers\Json::decodeIfJson((string)$entry['metadata']) ?: []),
            'history' => $this->plugin()->getAuditLog()->query(['assetId' => (int)$entry['assetId']])->orderBy(['id' => SORT_DESC])->limit(20)->all(),
            'can' => [
                'restore' => $this->can(AssetMonitor::PERMISSION_RESTORE),
                'purge' => $this->can(AssetMonitor::PERMISSION_PURGE),
                'download' => $this->can(AssetMonitor::PERMISSION_DOWNLOAD_BACKUPS),
            ],
        ]);
    }

    public function actionRestore(): Response
    {
        $mode = $this->bodyChoice('mode', [RecycleBin::MODE_EXACT, RecycleBin::MODE_NEW]);
        $results = $this->each($this->bodyIds('ids'), function(int $id, array $entry) use ($mode): string {
            $assetId = $this->plugin()->getRecycleBin()->restore($id, $mode, $this->user());
            $this->plugin()->getAuditLog()->log('restore.item', 'success', Craft::t('asset-monitor', '{file} restored ({mode}).', ['file' => $entry['filename'], 'mode' => $mode === RecycleBin::MODE_EXACT ? Craft::t('asset-monitor', 'same asset') : Craft::t('asset-monitor', 'as a new asset')]), ['recycleBinId' => $id, 'mode' => $mode], assetId: $assetId ?: null, volumeId: (int)$entry['volumeId'], bytes: (int)$entry['size']);

            return Craft::t('asset-monitor', 'Restored.');
        }, 'restore.item');

        return $this->finish($results, Craft::t('asset-monitor', 'Restored {count, number} {count, plural, =1{item} other{items}}.', ['count' => $results['done']]));
    }

    public function actionPurge(): Response
    {
        $results = $this->each($this->bodyIds('ids'), function(int $id, array $entry): string {
            $this->plugin()->getRecycleBin()->purge($id, $this->user());
            $this->plugin()->getAuditLog()->log('purge.item', 'success', Craft::t('asset-monitor', '{file} permanently deleted.', ['file' => $entry['filename']]), ['recycleBinId' => $id], assetId: (int)$entry['assetId'] ?: null, volumeId: (int)$entry['volumeId'], bytes: (int)$entry['size']);

            return Craft::t('asset-monitor', 'Permanently deleted.');
        }, 'purge.item');

        return $this->finish($results, Craft::t('asset-monitor', 'Permanently deleted {count, number} {count, plural, =1{item} other{items}}.', ['count' => $results['done']]));
    }

    /**
     * Sends a backup as a download. Always an attachment of unknown type, so a browser never
     * renders an SVG or HTML backup in the control panel.
     */
    public function actionDownload(): Response
    {
        $entry = $this->visibleEntry((int)$this->queryInt('id'));

        if (!in_array($entry['status'], [RecycleStatus::QUARANTINED->value, RecycleStatus::FAILED->value], true)) {
            throw new NotFoundHttpException();
        }

        try {
            $stream = $this->plugin()->getBackups()->readStream((string)$entry['backupLocation'], (string)$entry['backupPath']);
        } catch (CleanupException) {
            throw new NotFoundHttpException(Craft::t('asset-monitor', 'The backup file is missing.'));
        }

        $this->plugin()->getAuditLog()->log('backup.download', 'success', Craft::t('asset-monitor', 'Backup of {file} downloaded.', ['file' => $entry['filename']]), ['recycleBinId' => (int)$entry['id']], assetId: (int)$entry['assetId'] ?: null, volumeId: (int)$entry['volumeId']);
        $this->response->getHeaders()->set('X-Content-Type-Options', 'nosniff');
        $this->response->getHeaders()->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $this->response->sendStreamAsFile($stream, (string)$entry['filename'], ['mimeType' => 'application/octet-stream', 'inline' => false]);
    }

    /**
     * Runs an action for each item, recording each one's result; nothing is skipped silently.
     *
     * @param list<int> $ids
     * @return array{done: int, failures: list<array{name: string, reason: string}>}
     */
    private function each(array $ids, callable $action, string $logAction): array
    {
        $done = 0;
        $failures = [];

        foreach ($ids as $id) {
            $entry = $this->plugin()->getRecycleBin()->get($id);

            if ($entry === null || !$this->plugin()->getRecycleBin()->userMaySee($entry, $this->user())) {
                $failures[] = ['name' => "#$id", 'reason' => Craft::t('asset-monitor', 'Not found.')];
                continue;
            }

            try {
                $action($id, $entry);
                $done++;
            } catch (CleanupException $exception) {
                $failures[] = ['name' => (string)$entry['filename'], 'reason' => $exception->getMessage()];
                $this->plugin()->getAuditLog()->log($logAction, 'failed', $entry['filename'] . ': ' . $exception->getMessage(), ['recycleBinId' => $id], assetId: (int)$entry['assetId'] ?: null, volumeId: (int)$entry['volumeId']);
            }
        }

        return ['done' => $done, 'failures' => $failures];
    }

    /**
     * @param array{done: int, failures: list<array{name: string, reason: string}>} $results
     */
    private function finish(array $results, string $message): Response
    {
        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['success' => $results['failures'] === [], 'message' => $message, 'failures' => $results['failures']]);
        }

        if ($results['failures'] !== []) {
            if (Craft::$app->has('session')) {
                Craft::$app->getSession()->setFlash('assetmonitor-failures', $results['failures']);
            }
            $this->setFailFlash($message . ' ' . Craft::t('asset-monitor', 'Some could not be changed; see below.'));
        } else {
            $this->setSuccessFlash($message);
        }

        return $this->redirectToPostedUrl(null, 'asset-monitor/recycle-bin');
    }

    /**
     * @return array<string, mixed>
     */
    private function visibleEntry(int $id): array
    {
        $entry = $this->plugin()->getRecycleBin()->get($id) ?? throw new NotFoundHttpException();

        if (!$this->plugin()->getRecycleBin()->userMaySee($entry, $this->user())) {
            throw new ForbiddenHttpException();
        }

        return $entry;
    }
}
