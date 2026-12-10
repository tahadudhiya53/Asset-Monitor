<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * The manifest of one asset moved to the recycle bin: enough to restore it, kept even if the asset row is gone.
 *
 * @property int $id
 * @property int $assetId
 * @property string $status
 */
class RecycleBinRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_recycle_bin}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
