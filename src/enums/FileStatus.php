<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * What the last check of an asset's physical file found.
 *
 * Only {@see MISSING} means the filesystem answered that the file is not there. Every other
 * failure is kept apart, because a permission problem or a network error says nothing about
 * whether the file exists.
 */
enum FileStatus: string
{
    case OK = 'ok';
    case MISSING = 'missing';
    case PERMISSION = 'permission';
    case REMOTE_ERROR = 'remote-error';
    case TEMPORARY = 'temporary';
    case UNKNOWN = 'unknown';
    case NOT_CHECKED = 'not-checked';

    public function label(): string
    {
        return match ($this) {
            self::OK => Craft::t('asset-monitor', 'File found'),
            self::MISSING => Craft::t('asset-monitor', 'File missing'),
            self::PERMISSION => Craft::t('asset-monitor', 'Permission denied'),
            self::REMOTE_ERROR => Craft::t('asset-monitor', 'Storage error'),
            self::TEMPORARY => Craft::t('asset-monitor', 'Temporary network failure'),
            self::UNKNOWN => Craft::t('asset-monitor', 'Unknown file status'),
            self::NOT_CHECKED => Craft::t('asset-monitor', 'Not checked'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::OK => 'teal',
            self::MISSING => 'red',
            self::NOT_CHECKED => 'gray',
            default => 'orange',
        };
    }

    /** Whether the file could be reached and read. */
    public function isAccessible(): bool
    {
        return $this === self::OK;
    }

    /** Whether the check failed without learning if the file exists. */
    public function isInconclusive(): bool
    {
        return in_array($this, [self::PERMISSION, self::REMOTE_ERROR, self::TEMPORARY, self::UNKNOWN], true);
    }
}
