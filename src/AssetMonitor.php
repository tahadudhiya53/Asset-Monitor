<?php

namespace Tahadudhiya\AssetMonitor;

use Craft;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\base\Plugin;
use craft\elements\Asset;
use craft\events\ElementEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\ReplaceAssetEvent;
use craft\events\VolumeEvent;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use craft\services\Assets;
use craft\services\Elements;
use craft\services\UserPermissions;
use craft\services\Volumes;
use craft\web\UrlManager;
use Tahadudhiya\AssetMonitor\jobs\ProcessChangesJob;
use Tahadudhiya\AssetMonitor\models\Settings;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\services\Access;
use Tahadudhiya\AssetMonitor\services\AssetList;
use Tahadudhiya\AssetMonitor\services\AssetLookup;
use Tahadudhiya\AssetMonitor\services\AssetsUi;
use Tahadudhiya\AssetMonitor\services\AuditLog;
use Tahadudhiya\AssetMonitor\services\Backups;
use Tahadudhiya\AssetMonitor\services\Classification;
use Tahadudhiya\AssetMonitor\services\Cleanup;
use Tahadudhiya\AssetMonitor\services\Consolidation;
use Tahadudhiya\AssetMonitor\services\Crawler;
use Tahadudhiya\AssetMonitor\services\Detection;
use Tahadudhiya\AssetMonitor\services\ElementStates;
use Tahadudhiya\AssetMonitor\services\Exports;
use Tahadudhiya\AssetMonitor\services\FieldMap;
use Tahadudhiya\AssetMonitor\services\Hashes;
use Tahadudhiya\AssetMonitor\services\Inventory;
use Tahadudhiya\AssetMonitor\services\Issues;
use Tahadudhiya\AssetMonitor\services\Operations;
use Tahadudhiya\AssetMonitor\services\Protection;
use Tahadudhiya\AssetMonitor\services\RecycleBin;
use Tahadudhiya\AssetMonitor\services\Reports;
use Tahadudhiya\AssetMonitor\services\Scans;
use Tahadudhiya\AssetMonitor\services\Schedule;
use Tahadudhiya\AssetMonitor\services\SourceFiles;
use Tahadudhiya\AssetMonitor\services\Storage;
use Tahadudhiya\AssetMonitor\services\StorageScanner;
use Tahadudhiya\AssetMonitor\services\Usages;
use yii\base\Application;
use yii\base\Event;

/**
 * Asset Monitor — asset usage auditing, storage analytics, asset health and safe cleanup for
 * Craft CMS.
 *
 * The plugin class is bootstrap and registration only; everything else lives in services. Craft
 * gates the control panel section behind its own “Access Asset Monitor” permission; every
 * controller action also requires Asset Monitor's own permission for what it does, and anything
 * touching an asset also requires Craft's own permission for that asset.
 *
 * Installing changes nothing: no scan starts, no content or file is touched, nothing is crawled.
 *
 * @property-read Access $access
 * @property-read AssetList $assetList
 * @property-read AssetsUi $assetsUi
 * @property-read AssetLookup $assetLookup
 * @property-read AuditLog $auditLog
 * @property-read Backups $backups
 * @property-read Classification $classification
 * @property-read Cleanup $cleanup
 * @property-read Consolidation $consolidation
 * @property-read Crawler $crawler
 * @property-read Detection $detection
 * @property-read ElementStates $elementStates
 * @property-read Exports $exports
 * @property-read FieldMap $fieldMap
 * @property-read Hashes $hashes
 * @property-read Inventory $inventory
 * @property-read Issues $issues
 * @property-read Operations $operations
 * @property-read Protection $protection
 * @property-read RecycleBin $recycleBin
 * @property-read Reports $reports
 * @property-read Scans $scans
 * @property-read Schedule $schedule
 * @property-read SourceFiles $sourceFiles
 * @property-read Storage $storage
 * @property-read StorageScanner $storageScanner
 * @property-read Usages $usages
 */
class AssetMonitor extends Plugin
{
    public const PERMISSION_DASHBOARD = 'assetMonitor:viewDashboard';
    public const PERMISSION_ASSETS = 'assetMonitor:viewAssets';
    public const PERMISSION_USAGE = 'assetMonitor:viewUsage';
    public const PERMISSION_STORAGE = 'assetMonitor:viewStorage';
    public const PERMISSION_ISSUES = 'assetMonitor:viewIssues';
    public const PERMISSION_DUPLICATES = 'assetMonitor:viewDuplicates';
    public const PERMISSION_RUN_SCANS = 'assetMonitor:runScans';
    public const PERMISSION_CANCEL_SCANS = 'assetMonitor:cancelScans';
    public const PERMISSION_PROTECT = 'assetMonitor:manageProtection';
    public const PERMISSION_EXPORT = 'assetMonitor:exportReports';
    public const PERMISSION_DOWNLOAD_BACKUPS = 'assetMonitor:downloadBackups';
    public const PERMISSION_CONSOLIDATE = 'assetMonitor:consolidateDuplicates';
    public const PERMISSION_RECYCLE = 'assetMonitor:moveToRecycleBin';
    public const PERMISSION_RESTORE = 'assetMonitor:restoreAssets';
    public const PERMISSION_PURGE = 'assetMonitor:purgeAssets';
    public const PERMISSION_LOGS = 'assetMonitor:viewAuditLogs';
    public const PERMISSION_SETTINGS = 'assetMonitor:manageSettings';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    /** @var array<int, true> Elements changed during this request. */
    private array $changed = [];

    public static function config(): array
    {
        return [
            'components' => [
                'access' => ['class' => Access::class],
                'assetList' => ['class' => AssetList::class],
                'assetsUi' => ['class' => AssetsUi::class],
                'assetLookup' => ['class' => AssetLookup::class],
                'auditLog' => ['class' => AuditLog::class],
                'backups' => ['class' => Backups::class],
                'classification' => ['class' => Classification::class],
                'cleanup' => ['class' => Cleanup::class],
                'consolidation' => ['class' => Consolidation::class],
                'crawler' => ['class' => Crawler::class],
                'detection' => ['class' => Detection::class],
                'elementStates' => ['class' => ElementStates::class],
                'exports' => ['class' => Exports::class],
                'fieldMap' => ['class' => FieldMap::class],
                'hashes' => ['class' => Hashes::class],
                'inventory' => ['class' => Inventory::class],
                'issues' => ['class' => Issues::class],
                'operations' => ['class' => Operations::class],
                'protection' => ['class' => Protection::class],
                'recycleBin' => ['class' => RecycleBin::class],
                'reports' => ['class' => Reports::class],
                'scans' => ['class' => Scans::class],
                'schedule' => ['class' => Schedule::class],
                'sourceFiles' => ['class' => SourceFiles::class],
                'storage' => ['class' => Storage::class],
                'storageScanner' => ['class' => StorageScanner::class],
                'usages' => ['class' => Usages::class],
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerPermissions();
        $this->registerCpRoutes();
        $this->registerChangeTracking();
        $this->registerAssetScreens();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            Craft::$app->getView()->registerTwigExtension(new \Tahadudhiya\AssetMonitor\web\twig\Extension());
        }
    }

    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, static function(RegisterUserPermissionsEvent $event): void {
            $t = static fn(string $message): string => Craft::t('asset-monitor', $message);
            $event->permissions[] = [
                'heading' => $t('Asset Monitor'),
                'permissions' => [
                    self::PERMISSION_DASHBOARD => ['label' => $t('View the dashboard'), 'info' => $t('Totals only count assets in volumes the user can view.')],
                    self::PERMISSION_ASSETS => ['label' => $t('View assets'), 'info' => $t('Only assets in volumes the user can view.'), 'nested' => [
                        self::PERMISSION_USAGE => ['label' => $t('View asset usage')],
                        self::PERMISSION_DUPLICATES => ['label' => $t('View duplicates'), 'nested' => [
                            self::PERMISSION_CONSOLIDATE => ['label' => $t('Consolidate duplicates'), 'info' => $t('The user must also be allowed to edit the content that is changed.')],
                        ]],
                        self::PERMISSION_ISSUES => ['label' => $t('View asset issues')],
                        self::PERMISSION_PROTECT => ['label' => $t('Manage protected assets')],
                        self::PERMISSION_EXPORT => ['label' => $t('Export reports')],
                        self::PERMISSION_RECYCLE => ['label' => $t('Move assets to the recycle bin'), 'info' => $t('The user must also be allowed to delete the asset.')],
                        self::PERMISSION_RESTORE => ['label' => $t('Restore assets')],
                        self::PERMISSION_DOWNLOAD_BACKUPS => ['label' => $t('Download asset backups')],
                        self::PERMISSION_PURGE => ['label' => $t('Permanently delete assets'), 'warning' => $t('Permanently deleted assets can’t be restored.')],
                    ]],
                    self::PERMISSION_STORAGE => ['label' => $t('View storage analytics')],
                    self::PERMISSION_RUN_SCANS => ['label' => $t('Run scans'), 'nested' => [
                        self::PERMISSION_CANCEL_SCANS => ['label' => $t('Cancel scans')],
                    ]],
                    self::PERMISSION_LOGS => ['label' => $t('View history and audit logs')],
                    self::PERMISSION_SETTINGS => ['label' => $t('Manage settings')],
                ],
            ];
        });
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, static function(RegisterUrlRulesEvent $event): void {
            $event->rules += [
                'asset-monitor' => 'asset-monitor/dashboard/index',
                'asset-monitor/assets' => 'asset-monitor/assets/index',
                'asset-monitor/assets/<assetId:\d+>' => 'asset-monitor/assets/view',
                'asset-monitor/usage' => 'asset-monitor/usage/index',
                'asset-monitor/unused' => 'asset-monitor/unused/index',
                'asset-monitor/duplicates' => 'asset-monitor/duplicates/index',
                'asset-monitor/duplicates/<hash:[0-9a-f]{64}>' => 'asset-monitor/duplicates/group',
                'asset-monitor/storage' => 'asset-monitor/storage/index',
                'asset-monitor/issues' => 'asset-monitor/issues/index',
                'asset-monitor/protected' => 'asset-monitor/protection/index',
                'asset-monitor/recycle-bin' => 'asset-monitor/recycle-bin/index',
                'asset-monitor/recycle-bin/<id:\d+>' => 'asset-monitor/recycle-bin/view',
                'asset-monitor/cleanup/<operationId:\d+>' => 'asset-monitor/cleanup/review',
                'asset-monitor/history' => 'asset-monitor/history/index',
                'asset-monitor/history/scans/<scanId:\d+>' => 'asset-monitor/history/scan',
                'asset-monitor/history/operations/<operationId:\d+>' => 'asset-monitor/history/operation',
                'asset-monitor/reports' => 'asset-monitor/reports/index',
                'asset-monitor/settings' => 'asset-monitor/settings/index',
            ];
        });
    }

    /**
     * Keeps results current: saved, deleted and restored elements and replaced files are
     * remembered during the request, and read again in the background once it ends (one job for
     * many saves). Failures are logged, never break the save that caused them.
     */
    private function registerChangeTracking(): void
    {
        $remember = function(ElementEvent $event): void {
            $element = $event->element;

            if ($element->propagating || $element->id === null) {
                return;
            }

            $this->remember($element);
        };

        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $remember);
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, function(ElementEvent $event) use ($remember): void {
            if ($event->element instanceof Asset) {
                // A deleted (or trashed) asset is forgotten now; the recycle bin keeps its own record.
                $this->safely(fn() => $this->getInventory()->forget([(int)$event->element->id]), 'forgetting a deleted asset');
            }

            $remember($event);
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, function(ElementEvent $event) use ($remember): void {
            $element = $event->element;

            if ($element instanceof Asset) {
                $this->safely(fn() => $this->getRecycleBin()->afterNativeRestore($element), 'putting back the file of a restored asset');
            }

            $remember($event);
        });
        Event::on(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, function(ReplaceAssetEvent $event): void {
            $this->remember($event->asset);
        });
        Event::on(Volumes::class, Volumes::EVENT_AFTER_SAVE_VOLUME, function(VolumeEvent $event): void {
            // Its URL or storage may have changed: every result in it needs a rescan.
            $this->safely(function() use ($event): void {
                $this->getAssetLookup()->reset();
                Db::update(AssetRecord::TABLE, ['stale' => true], ['volumeId' => $event->volume->id], [], false);
            }, 'marking a changed volume for rescanning');
        });

        Craft::$app->on(Application::EVENT_AFTER_REQUEST, function(): void {
            $this->flushChanges();
        });
    }

    /**
     * Craft's own asset screens: a Usage column on the Assets index ("Used 3 times", "Potentially
     * unused"…) and a usage box in the asset editor. Only for people who may view Asset Monitor's
     * assets; failures are logged and never break Craft's screens.
     */
    private function registerAssetScreens(): void
    {
        $label = static fn(): string => Craft::t('asset-monitor', 'Usage');

        Event::on(Asset::class, \craft\base\Element::EVENT_REGISTER_TABLE_ATTRIBUTES, function(\craft\events\RegisterElementTableAttributesEvent $event) use ($label): void {
            if ($this->getAssetsUi()->userMayView()) {
                $event->tableAttributes[AssetsUi::TABLE_ATTRIBUTE] = ['label' => $label()];
            }
        });

        Event::on(Asset::class, \craft\base\Element::EVENT_REGISTER_DEFAULT_TABLE_ATTRIBUTES, function(\craft\events\RegisterElementDefaultTableAttributesEvent $event): void {
            if ($this->getAssetsUi()->userMayView()) {
                $event->tableAttributes[] = AssetsUi::TABLE_ATTRIBUTE;
            }
        });

        Event::on(Asset::class, \craft\base\Element::EVENT_DEFINE_ATTRIBUTE_HTML, function(\craft\events\DefineAttributeHtmlEvent $event): void {
            if ($event->attribute !== AssetsUi::TABLE_ATTRIBUTE) {
                return;
            }

            /** @var Asset $asset */
            $asset = $event->sender;

            try {
                $event->html = $this->getAssetsUi()->userMayView() ? $this->getAssetsUi()->tableAttributeHtml($asset) : '';
            } catch (\Throwable $exception) {
                Craft::error('Asset Monitor failed rendering the Usage column: ' . $exception->getMessage(), __METHOD__);
                $event->html = '';
            }
        });

        Event::on(Asset::class, \craft\base\Element::EVENT_DEFINE_SIDEBAR_HTML, function(\craft\events\DefineHtmlEvent $event): void {
            if (!Craft::$app->getRequest()->getIsCpRequest() || !$this->getAssetsUi()->userMayView()) {
                return;
            }

            try {
                /** @var Asset $asset */
                $asset = $event->sender;
                $event->html .= $this->getAssetsUi()->sidebarHtml($asset);
            } catch (\Throwable $exception) {
                Craft::error('Asset Monitor failed rendering the asset sidebar: ' . $exception->getMessage(), __METHOD__);
            }
        });
    }

    private function remember(ElementInterface $element): void
    {
        $this->changed[(int)$element->id] = true;

        // Long-running processes (queue workers, console resaves) never end a request in between.
        if (count($this->changed) >= 500) {
            $this->flushChanges();
        }
    }

    /** Records the elements changed so far, and queues the job that reads them again. */
    public function flushChanges(): void
    {
        if ($this->changed === [] || !$this->isInstalled) {
            return;
        }

        $ids = array_keys($this->changed);
        $this->changed = [];

        $this->safely(function() use ($ids): void {
            if (!Craft::$app->getDb()->tableExists(AssetRecord::TABLE)) {
                return;
            }

            $this->getDetection()->rememberChanges($ids);
            ProcessChangesJob::schedule();
        }, 'recording content changes');
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();

        if ($item === null) {
            return null;
        }

        $user = Craft::$app->getUser();
        $subnav = [];
        $add = static function(string $key, string $label, string $url, ?string $permission) use (&$subnav, $user): void {
            if ($permission === null || $user->checkPermission($permission)) {
                $subnav[$key] = ['label' => Craft::t('asset-monitor', $label), 'url' => $url];
            }
        };

        $add('dashboard', 'Dashboard', 'asset-monitor', self::PERMISSION_DASHBOARD);
        $add('assets', 'All Assets', 'asset-monitor/assets', self::PERMISSION_ASSETS);
        $add('usage', 'Asset Usage', 'asset-monitor/usage', self::PERMISSION_USAGE);
        $add('unused', 'Unused Assets', 'asset-monitor/unused', self::PERMISSION_ASSETS);
        $add('duplicates', 'Duplicates', 'asset-monitor/duplicates', self::PERMISSION_DUPLICATES);
        $add('storage', 'Storage Analytics', 'asset-monitor/storage', self::PERMISSION_STORAGE);
        $add('issues', 'Asset Issues', 'asset-monitor/issues', self::PERMISSION_ISSUES);
        $add('protected', 'Protected Assets', 'asset-monitor/protected', self::PERMISSION_ASSETS);
        $add('recycle-bin', 'Recycle Bin', 'asset-monitor/recycle-bin', self::PERMISSION_ASSETS);
        $add('history', 'History & Reports', 'asset-monitor/history', self::PERMISSION_LOGS);
        $add('settings', 'Settings', 'asset-monitor/settings', self::PERMISSION_SETTINGS);

        $item['label'] = Craft::t('asset-monitor', 'Asset Monitor');
        $item['subnav'] = $subnav;

        return $item;
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('asset-monitor/settings'));
    }

    public function getSettings(): Settings
    {
        /** @var Settings */
        return parent::getSettings();
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * Runs work triggered by someone else's request, so a failure is logged instead of breaking it.
     */
    private function safely(callable $work, string $what): void
    {
        try {
            $work();
        } catch (\Throwable $exception) {
            Craft::error(sprintf('Asset Monitor failed %s: %s', $what, $exception->getMessage()), __METHOD__);
        }
    }

    // Services

    public function getAccess(): Access
    {
        /** @var Access */
        return $this->get('access');
    }

    public function getAssetList(): AssetList
    {
        /** @var AssetList */
        return $this->get('assetList');
    }

    public function getAssetsUi(): AssetsUi
    {
        /** @var AssetsUi */
        return $this->get('assetsUi');
    }

    public function getAssetLookup(): AssetLookup
    {
        /** @var AssetLookup */
        return $this->get('assetLookup');
    }

    public function getAuditLog(): AuditLog
    {
        /** @var AuditLog */
        return $this->get('auditLog');
    }

    public function getBackups(): Backups
    {
        /** @var Backups */
        return $this->get('backups');
    }

    public function getClassification(): Classification
    {
        /** @var Classification */
        return $this->get('classification');
    }

    public function getCleanup(): Cleanup
    {
        /** @var Cleanup */
        return $this->get('cleanup');
    }

    public function getConsolidation(): Consolidation
    {
        /** @var Consolidation */
        return $this->get('consolidation');
    }

    public function getCrawler(): Crawler
    {
        /** @var Crawler */
        return $this->get('crawler');
    }

    public function getDetection(): Detection
    {
        /** @var Detection */
        return $this->get('detection');
    }

    public function getElementStates(): ElementStates
    {
        /** @var ElementStates */
        return $this->get('elementStates');
    }

    public function getExports(): Exports
    {
        /** @var Exports */
        return $this->get('exports');
    }

    public function getFieldMap(): FieldMap
    {
        /** @var FieldMap */
        return $this->get('fieldMap');
    }

    public function getHashes(): Hashes
    {
        /** @var Hashes */
        return $this->get('hashes');
    }

    public function getInventory(): Inventory
    {
        /** @var Inventory */
        return $this->get('inventory');
    }

    public function getIssues(): Issues
    {
        /** @var Issues */
        return $this->get('issues');
    }

    public function getOperations(): Operations
    {
        /** @var Operations */
        return $this->get('operations');
    }

    public function getProtection(): Protection
    {
        /** @var Protection */
        return $this->get('protection');
    }

    public function getRecycleBin(): RecycleBin
    {
        /** @var RecycleBin */
        return $this->get('recycleBin');
    }

    public function getReports(): Reports
    {
        /** @var Reports */
        return $this->get('reports');
    }

    public function getScans(): Scans
    {
        /** @var Scans */
        return $this->get('scans');
    }

    public function getSchedule(): Schedule
    {
        /** @var Schedule */
        return $this->get('schedule');
    }

    public function getSourceFiles(): SourceFiles
    {
        /** @var SourceFiles */
        return $this->get('sourceFiles');
    }

    public function getStorage(): Storage
    {
        /** @var Storage */
        return $this->get('storage');
    }

    public function getStorageScanner(): StorageScanner
    {
        /** @var StorageScanner */
        return $this->get('storageScanner');
    }

    public function getUsages(): Usages
    {
        /** @var Usages */
        return $this->get('usages');
    }
}
