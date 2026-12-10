<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One piece of usage evidence: where one asset was found referenced, and how.
 *
 * @property int $id
 * @property string $usageKey
 * @property int $assetId
 * @property string $sourceType
 * @property string $detector
 */
class UsageRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_usages}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
