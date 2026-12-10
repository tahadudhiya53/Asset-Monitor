<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * Where an asset stands on usage, as the last classification found it. Exactly one per asset.
 *
 * Health flags (duplicate, oversized, missing file…) and protection are kept apart from this: an
 * asset can be used, protected, duplicated and oversized at once.
 */
enum UsageStatus: string
{
    case USED = 'used';
    case UNUSED = 'unused';
    case DRAFT_ONLY = 'draft';
    case REVISION_ONLY = 'revision';
    case UNCERTAIN = 'uncertain';
    case NOT_SCANNED = 'not-scanned';

    public function label(): string
    {
        return match ($this) {
            self::USED => Craft::t('asset-monitor', 'Used'),
            self::UNUSED => Craft::t('asset-monitor', 'Potentially unused'),
            self::DRAFT_ONLY => Craft::t('asset-monitor', 'Draft only'),
            self::REVISION_ONLY => Craft::t('asset-monitor', 'Revision only'),
            self::UNCERTAIN => Craft::t('asset-monitor', 'Uncertain'),
            self::NOT_SCANNED => Craft::t('asset-monitor', 'Not scanned'),
        };
    }

    /** One of Craft's status colours. Never the only signal: the label is always shown with it. */
    public function color(): string
    {
        return match ($this) {
            self::USED => 'teal',
            self::UNUSED => 'orange',
            self::DRAFT_ONLY, self::REVISION_ONLY => 'blue',
            self::UNCERTAIN => 'yellow',
            self::NOT_SCANNED => 'gray',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::USED => Craft::t('asset-monitor', 'References were found in live content, templates, the website or a rule.'),
            self::UNUSED => Craft::t('asset-monitor', 'Every check finished and found no reference. It may still be used outside Craft or in ways that can’t be detected.'),
            self::DRAFT_ONLY => Craft::t('asset-monitor', 'Only drafts reference it. Drafts may still be published.'),
            self::REVISION_ONLY => Craft::t('asset-monitor', 'Only earlier revisions reference it. Reverting to them would need it.'),
            self::UNCERTAIN => Craft::t('asset-monitor', 'A check could not finish, or something may reference it in a way that can’t be resolved.'),
            self::NOT_SCANNED => Craft::t('asset-monitor', 'No completed scan has looked at it yet.'),
        };
    }

    /** @return list<self> */
    public static function ordered(): array
    {
        return [self::USED, self::UNUSED, self::DRAFT_ONLY, self::REVISION_ONLY, self::UNCERTAIN, self::NOT_SCANNED];
    }
}
