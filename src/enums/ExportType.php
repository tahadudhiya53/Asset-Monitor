<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;
use craft\elements\User;
use Tahadudhiya\AssetMonitor\AssetMonitor;

enum ExportType: string
{
    case INVENTORY = 'inventory';
    case UNUSED = 'unused';
    case DUPLICATES = 'duplicates';
    case STORAGE = 'storage';
    case USAGE = 'usage';
    case MISSING = 'missing';
    case UNINDEXED = 'unindexed';
    case OVERSIZED = 'oversized';
    case CLEANUP_HISTORY = 'cleanup-history';
    case SCAN_HISTORY = 'scan-history';
    case AUDIT_LOG = 'audit-log';
    case ZIP = 'zip';

    public function label(): string
    {
        return match ($this) {
            self::INVENTORY => Craft::t('asset-monitor', 'Full asset inventory'),
            self::UNUSED => Craft::t('asset-monitor', 'Potentially unused assets'),
            self::DUPLICATES => Craft::t('asset-monitor', 'Duplicate assets'),
            self::STORAGE => Craft::t('asset-monitor', 'Storage analytics'),
            self::USAGE => Craft::t('asset-monitor', 'Asset usage'),
            self::MISSING => Craft::t('asset-monitor', 'Missing files'),
            self::UNINDEXED => Craft::t('asset-monitor', 'Unindexed files'),
            self::OVERSIZED => Craft::t('asset-monitor', 'Oversized assets'),
            self::CLEANUP_HISTORY => Craft::t('asset-monitor', 'Cleanup history'),
            self::SCAN_HISTORY => Craft::t('asset-monitor', 'Scan history'),
            self::AUDIT_LOG => Craft::t('asset-monitor', 'Audit log'),
            self::ZIP => Craft::t('asset-monitor', 'Selected assets (ZIP)'),
        };
    }

    public function isCsv(): bool
    {
        return $this !== self::ZIP;
    }

    /**
     * The permission a report needs: the one of the page its data comes from. The single place
     * this is decided, for creating reports and for listing the ones a person may create.
     */
    public function permission(): string
    {
        return match ($this) {
            self::DUPLICATES => AssetMonitor::PERMISSION_DUPLICATES,
            self::STORAGE => AssetMonitor::PERMISSION_STORAGE,
            self::USAGE => AssetMonitor::PERMISSION_USAGE,
            self::MISSING, self::UNINDEXED, self::OVERSIZED => AssetMonitor::PERMISSION_ISSUES,
            self::CLEANUP_HISTORY, self::SCAN_HISTORY, self::AUDIT_LOG => AssetMonitor::PERMISSION_LOGS,
            default => AssetMonitor::PERMISSION_ASSETS,
        };
    }

    /** The audit log can name people and settings changes, so only admins export it. */
    public function adminOnly(): bool
    {
        return $this === self::AUDIT_LOG;
    }

    public function allows(User $user): bool
    {
        return $user->can($this->permission()) && (!$this->adminOnly() || $user->admin);
    }

    /** @return list<self> */
    public static function forUser(User $user): array
    {
        return array_values(array_filter(self::csvTypes(), static fn(self $type): bool => $type->allows($user)));
    }

    /** @return list<self> */
    public static function csvTypes(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $type): bool => $type->isCsv()));
    }
}
