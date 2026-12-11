<?php

namespace Tahadudhiya\AssetMonitor\controllers;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\models\Settings;
use Tahadudhiya\AssetMonitor\services\Navigation;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Asset Monitor's settings. They live in project config, so they can only be changed where admin
 * changes are allowed; anything set in `config/asset-monitor.php` is shown but can't be changed
 * here. Safety rules that aren't settings are listed on the page, so nobody looks for a switch.
 */
class SettingsController extends BaseController
{
    /** What the settings page may change. Config-file-only settings (crawlAllowPrivateNetwork) are left out. */
    public const EDITABLE = [
        'autoScan', 'scanSchedule', 'scheduledScanType', 'scanWindowStart', 'scanWindowEnd', 'volumes', 'excludedVolumes', 'excludedFolders', 'pageSize',
        'scanContent', 'scanContentUrls', 'scanTemplates', 'sourcePaths', 'excludedSourcePaths', 'sourceExtensions', 'maxSourceFileSize', 'dynamicReferencesUncertain',
        'frontendScanEnabled', 'frontendDomains', 'frontendStartUrls', 'frontendSitemaps', 'crawlDepth', 'crawlMaxPages', 'crawlTimeout', 'crawlDelay', 'crawlMaxBytes',
        'storageWarningMb', 'oversizedThresholds', 'hashDuplicates', 'hashRemoteFiles', 'maxHashFileSizeMb', 'findUnindexedFiles', 'listRemoteFilesystems', 'reportTransforms', 'unexpectedExtensions',
        'cleanupEnabled', 'minAssetAgeDays', 'maxScanAgeHours', 'backupFs', 'recycleRetentionDays', 'maxBulkCleanup', 'autoPurge',
        'scanBatchSize', 'contentBatchSize', 'hashBatchSize', 'sourceBatchSize', 'crawlBatchSize', 'remoteRequestDelay', 'retryLimit', 'jobTimeout',
        'maxExportRows', 'directExportRows', 'maxZipFiles', 'maxZipMb', 'exportRetentionDays', 'logRetentionDays',
        'notifyScanComplete', 'notifyScanFailure', 'notifyStorageThreshold', 'notifyCleanup', 'reportFrequency', 'reportRecipients',
    ];

    protected function permissions(): array
    {
        // Each tab checks its own permission (protection rules need a different one).
        return ['index' => [], 'save' => AssetMonitor::PERMISSION_SETTINGS];
    }

    protected function postActions(): array
    {
        return ['save'];
    }

    public function actionIndex(?Settings $settings = null): Response
    {
        $plugin = $this->plugin();
        $user = $this->user();
        $navigation = $plugin->getNavigation();
        $tab = $navigation->currentTab(Navigation::SETTINGS, $this->queryChoice('tab', array_keys($navigation->sections()[Navigation::SETTINGS]['tabs'])), $user)
            ?? throw new ForbiddenHttpException();
        $common = ['tab' => $tab, 'tabs' => $navigation->tabs(Navigation::SETTINGS, $user)];

        if ($tab === 'protection') {
            $this->requirePermission(AssetMonitor::PERMISSION_PROTECT);
            $type = $this->queryChoice('type', array_map(static fn(\Tahadudhiya\AssetMonitor\enums\ProtectionType $t): string => $t->value, \Tahadudhiya\AssetMonitor\enums\ProtectionType::cases()));

            return $this->renderTemplate('asset-monitor/settings/_protection', $common + $plugin->getPageData()->protectionRules($user, $type, (int)$this->queryInt('page', 1), $plugin->getSettings()->pageSize) + [
                'volumes' => $this->viewableVolumes(),
            ]);
        }

        $this->requirePermission(AssetMonitor::PERMISSION_SETTINGS);
        $settings ??= $plugin->getSettings();
        $general = Craft::$app->getConfig()->getGeneral();

        return $this->renderTemplate('asset-monitor/settings/_index', $common + [
            'settings' => $settings,
            'readOnly' => !$general->allowAdminChanges,
            'overrides' => array_keys(Craft::$app->getConfig()->getConfigFromFile('asset-monitor')),
            'volumes' => Craft::$app->getVolumes()->getAllVolumes(),
            'filesystems' => Craft::$app->getFs()->getAllFilesystems(),
            'detectors' => $plugin->getDetection()->all(),
            'backupProblem' => $plugin->getBackups()->problem(0),
            'backupLocation' => $plugin->getBackups()->currentLocation(),
            'softDeleteDays' => (int)floor((int)$general->softDeleteDuration / 86400),
            'sizeGroups' => Settings::SIZE_GROUPS,
        ]);
    }

    public function actionSave(): ?Response
    {
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('Settings can only be changed where admin changes are allowed.');
        }

        $plugin = $this->plugin();
        $posted = $this->request->getBodyParam('settings', []);
        $posted = is_array($posted) ? $posted : [];
        $overrides = array_keys(Craft::$app->getConfig()->getConfigFromFile('asset-monitor'));
        $values = $plugin->getSettings()->toArray();

        foreach (self::EDITABLE as $name) {
            if (!in_array($name, $overrides, true) && array_key_exists($name, $posted)) {
                $values[$name] = $posted[$name];
            }
        }

        // Unticked lightswitches post an empty string; empty optional numbers mean "none".
        foreach (['storageWarningMb', 'backupFs'] as $nullable) {
            if (($values[$nullable] ?? null) === '') {
                $values[$nullable] = null;
            }
        }

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $values)) {
            return $this->asModelFailure($plugin->getSettings(), Craft::t('asset-monitor', 'Couldn’t save the settings.'), 'settings');
        }

        $plugin->getAuditLog()->log('settings.saved', 'success', Craft::t('asset-monitor', 'Settings saved.'));

        return $this->asSuccess(Craft::t('asset-monitor', 'Settings saved.'));
    }
}
