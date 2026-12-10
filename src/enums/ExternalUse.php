<?php

namespace Tahadudhiya\AssetMonitor\enums;

use Craft;

/**
 * Why a protection rule exists, when it is for use outside Craft. Nothing detects these uses: they
 * are recorded by people who know about them.
 */
enum ExternalUse: string
{
    case GENERAL = 'general';
    case EMAIL = 'email';
    case MOBILE_APP = 'mobile-app';
    case EXTERNAL_SITE = 'external-site';
    case API = 'api';
    case HEADLESS = 'headless';
    case GRAPHQL = 'graphql';
    case CDN = 'cdn';
    case INTEGRATION = 'integration';
    case SHARED_STORAGE = 'shared-storage';
    case DYNAMIC = 'dynamic';

    public function label(): string
    {
        return match ($this) {
            self::GENERAL => Craft::t('asset-monitor', 'Keep (general)'),
            self::EMAIL => Craft::t('asset-monitor', 'Email campaigns'),
            self::MOBILE_APP => Craft::t('asset-monitor', 'Mobile app'),
            self::EXTERNAL_SITE => Craft::t('asset-monitor', 'Another website'),
            self::API => Craft::t('asset-monitor', 'API consumers'),
            self::HEADLESS => Craft::t('asset-monitor', 'Headless front end'),
            self::GRAPHQL => Craft::t('asset-monitor', 'GraphQL consumers'),
            self::CDN => Craft::t('asset-monitor', 'Shared CDN asset'),
            self::INTEGRATION => Craft::t('asset-monitor', 'External integration'),
            self::SHARED_STORAGE => Craft::t('asset-monitor', 'Shared storage'),
            self::DYNAMIC => Craft::t('asset-monitor', 'Dynamic reference'),
        };
    }
}
