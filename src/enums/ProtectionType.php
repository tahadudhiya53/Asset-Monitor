<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/** What a protection rule matches. */
enum ProtectionType: string
{
    case ASSET = 'asset';
    case VOLUME = 'volume';
    case FOLDER = 'folder';
    case FILENAME = 'filename';
    case PATH = 'path';
    case EXTENSION = 'extension';

    public function label(): string
    {
        return match ($this) {
            self::ASSET => Craft::t('asset-monitor', 'Asset'),
            self::VOLUME => Craft::t('asset-monitor', 'Volume'),
            self::FOLDER => Craft::t('asset-monitor', 'Folder'),
            self::FILENAME => Craft::t('asset-monitor', 'File name pattern'),
            self::PATH => Craft::t('asset-monitor', 'Path pattern'),
            self::EXTENSION => Craft::t('asset-monitor', 'File extension'),
        };
    }

    /** Whether the rule's value is a typed pattern rather than a chosen asset, volume or folder. */
    public function hasPattern(): bool
    {
        return in_array($this, [self::FILENAME, self::PATH, self::EXTENSION], true);
    }
}
