<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * The state of the content holding a reference. Disabled and unpublished content is
 * {@see LIVE}: it can be enabled at any time.
 */
enum SourceState: string
{
    case LIVE = 'live';
    case DRAFT = 'draft';
    case REVISION = 'revision';
    case TRASHED = 'trashed';

    public function label(): string
    {
        return match ($this) {
            self::LIVE => Craft::t('asset-monitor', 'Current content'),
            self::DRAFT => Craft::t('asset-monitor', 'Draft'),
            self::REVISION => Craft::t('asset-monitor', 'Revision'),
            self::TRASHED => Craft::t('asset-monitor', 'In the trash'),
        };
    }
}
