<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One page of a website crawl: queued, fetched or failed.
 *
 * @property int $id
 * @property int $scanId
 * @property string $url
 */
class CrawlUrlRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_crawl_urls}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
