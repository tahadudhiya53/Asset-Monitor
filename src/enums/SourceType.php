<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/** Where a piece of usage evidence was found. */
enum SourceType: string
{
    case RELATION = 'relation';
    case CONTENT = 'content';
    case USER_PHOTO = 'user-photo';
    case TEMPLATE = 'template';
    case FRONTEND = 'frontend';
    case CUSTOM = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::RELATION => Craft::t('asset-monitor', 'Relation field'),
            self::CONTENT => Craft::t('asset-monitor', 'Field content'),
            self::USER_PHOTO => Craft::t('asset-monitor', 'User photo'),
            self::TEMPLATE => Craft::t('asset-monitor', 'Template or source file'),
            self::FRONTEND => Craft::t('asset-monitor', 'Website page'),
            self::CUSTOM => Craft::t('asset-monitor', 'Other detector'),
        };
    }
}
