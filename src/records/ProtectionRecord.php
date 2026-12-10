<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One protection rule: assets it matches are never offered for cleanup while it is active.
 *
 * @property int $id
 * @property string $type
 * @property int|null $assetId
 */
class ProtectionRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_protections}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
