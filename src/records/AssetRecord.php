<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One row per asset Asset Monitor has looked at: what the last scan found. Never a copy of Craft's asset.
 *
 * @property int $assetId
 * @property int $volumeId
 * @property string $usageStatus
 * @property string $fileStatus
 * @property string|null $contentHash
 */
class AssetRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_assets}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
