<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\elements\User;
use craft\helpers\UrlHelper;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use yii\base\Component;

/**
 * The one place Asset Monitor's structure is defined: its five sections, each section's tabs,
 * the permission each needs, and where old addresses now lead. The control panel nav, every page's
 * tab bar, the controllers' access checks and the redirects all read it, so a section or tab is
 * defined once.
 *
 * Every feature lives in exactly one tab:
 *
 * - Overview: totals, scans in progress, storage and charts.
 * - Assets: one list, with views by usage status, plus duplicates, issues (including unindexed
 *   files) and protected assets; each asset's page shows where it is used.
 * - Cleanup: potentially unused assets (the only place cleanup starts) and the recycle bin.
 * - History: scans, cleanup operations, the audit log, and every report and export.
 * - Settings: scanning, cleanup and backups, notifications, protection rules, advanced options.
 */
class Navigation extends Component
{
    public const OVERVIEW = 'overview';
    public const ASSETS = 'assets';
    public const CLEANUP = 'cleanup';
    public const HISTORY = 'history';
    public const SETTINGS = 'settings';

    /**
     * The sections in order: label, URL, the permissions any of which opens it, and its tabs
     * (label, the permission it needs, the query parameter value it is reached with).
     *
     * @return array<string, array{label: string, path: string, permissions: list<string>, param: string|null, tabs: array<string, array{label: string, permission: string}>}>
     */
    public function sections(): array
    {
        $t = static fn(string $message): string => Craft::t('asset-monitor', $message);

        return [
            self::OVERVIEW => [
                'label' => $t('Overview'),
                'path' => 'asset-monitor',
                'permissions' => [AssetMonitor::PERMISSION_DASHBOARD],
                'param' => null,
                'tabs' => [],
            ],
            self::ASSETS => [
                'label' => $t('Assets'),
                'path' => 'asset-monitor/assets',
                'permissions' => [AssetMonitor::PERMISSION_ASSETS],
                'param' => 'view',
                'tabs' => [
                    'all' => ['label' => $t('All'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                    'used' => ['label' => $t('Used'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                    'review' => ['label' => $t('Drafts & revisions'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                    'uncertain' => ['label' => $t('Uncertain'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                    'not-scanned' => ['label' => $t('Not scanned'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                    'duplicates' => ['label' => $t('Duplicates'), 'permission' => AssetMonitor::PERMISSION_DUPLICATES],
                    'issues' => ['label' => $t('Issues'), 'permission' => AssetMonitor::PERMISSION_ISSUES],
                    'protected' => ['label' => $t('Protected'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                ],
            ],
            self::CLEANUP => [
                'label' => $t('Cleanup'),
                'path' => 'asset-monitor/cleanup',
                'permissions' => [AssetMonitor::PERMISSION_ASSETS],
                'param' => 'tab',
                'tabs' => [
                    'unused' => ['label' => $t('Potentially unused'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                    'bin' => ['label' => $t('Recycle bin'), 'permission' => AssetMonitor::PERMISSION_ASSETS],
                ],
            ],
            self::HISTORY => [
                'label' => $t('History'),
                'path' => 'asset-monitor/history',
                'permissions' => [AssetMonitor::PERMISSION_LOGS, AssetMonitor::PERMISSION_EXPORT],
                'param' => 'tab',
                'tabs' => [
                    'scans' => ['label' => $t('Scans'), 'permission' => AssetMonitor::PERMISSION_LOGS],
                    'operations' => ['label' => $t('Cleanups & restores'), 'permission' => AssetMonitor::PERMISSION_LOGS],
                    'log' => ['label' => $t('Audit log'), 'permission' => AssetMonitor::PERMISSION_LOGS],
                    'reports' => ['label' => $t('Reports & exports'), 'permission' => AssetMonitor::PERMISSION_EXPORT],
                ],
            ],
            self::SETTINGS => [
                'label' => $t('Settings'),
                'path' => 'asset-monitor/settings',
                'permissions' => [AssetMonitor::PERMISSION_SETTINGS, AssetMonitor::PERMISSION_PROTECT],
                'param' => 'tab',
                'tabs' => [
                    'scanning' => ['label' => $t('Scanning'), 'permission' => AssetMonitor::PERMISSION_SETTINGS],
                    'cleanup' => ['label' => $t('Cleanup & backups'), 'permission' => AssetMonitor::PERMISSION_SETTINGS],
                    'notifications' => ['label' => $t('Notifications'), 'permission' => AssetMonitor::PERMISSION_SETTINGS],
                    'protection' => ['label' => $t('Protection rules'), 'permission' => AssetMonitor::PERMISSION_PROTECT],
                    'advanced' => ['label' => $t('Advanced'), 'permission' => AssetMonitor::PERMISSION_SETTINGS],
                ],
            ],
        ];
    }

    /** Whether the user may open a section (any of its permissions). */
    public function canSee(string $section, ?User $user = null): bool
    {
        foreach ($this->sections()[$section]['permissions'] ?? [] as $permission) {
            if ($this->allows($permission, $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A section's tabs the user may open, as Craft's page tabs (label and URL), keyed by tab.
     *
     * @param array<string, mixed> $keep Other query parameters every tab link keeps.
     * @return array<string, array{label: string, url: string}>
     */
    public function tabs(string $section, ?User $user = null, array $keep = []): array
    {
        $definition = $this->sections()[$section];
        $tabs = [];

        foreach ($definition['tabs'] as $key => $tab) {
            if ($this->allows($tab['permission'], $user)) {
                $tabs[$key] = ['label' => $tab['label'], 'url' => UrlHelper::cpUrl($definition['path'], [$definition['param'] => $key] + $keep)];
            }
        }

        return $tabs;
    }

    /**
     * The tab to show: the one asked for if the user may open it, otherwise their first.
     *
     * @return string|null Null when the user may open none.
     */
    public function currentTab(string $section, ?string $asked, ?User $user = null): ?string
    {
        $tabs = $this->tabs($section, $user);

        return $asked !== null && isset($tabs[$asked]) ? $asked : (array_key_first($tabs) ?: null);
    }

    /**
     * The control panel nav items the user may see.
     *
     * @return array<string, array{label: string, url: string}>
     */
    public function subnav(?User $user = null): array
    {
        $items = [];

        foreach ($this->sections() as $key => $section) {
            if ($this->canSee($key, $user)) {
                $items[$key] = ['label' => $section['label'], 'url' => $section['path']];
            }
        }

        return $items;
    }

    /**
     * Where the addresses of earlier versions' pages now lead, so bookmarks and links keep working.
     *
     * @return array<string, string> Old path => new path with query string.
     */
    public static function legacyRedirects(): array
    {
        return [
            'asset-monitor/unused' => 'asset-monitor/cleanup?tab=unused',
            'asset-monitor/usage' => 'asset-monitor/assets',
            'asset-monitor/duplicates' => 'asset-monitor/assets?view=duplicates',
            'asset-monitor/storage' => 'asset-monitor',
            'asset-monitor/issues' => 'asset-monitor/assets?view=issues',
            'asset-monitor/protected' => 'asset-monitor/assets?view=protected',
            'asset-monitor/recycle-bin' => 'asset-monitor/cleanup?tab=bin',
            'asset-monitor/reports' => 'asset-monitor/history?tab=reports',
        ];
    }

    private function allows(string $permission, ?User $user): bool
    {
        if ($user !== null) {
            return $user->admin || $user->can($permission);
        }

        try {
            return Craft::$app->getUser()->checkPermission($permission);
        } catch (\Throwable) {
            return false;
        }
    }
}
