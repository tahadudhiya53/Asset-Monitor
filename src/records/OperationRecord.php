<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One cleanup, restore, purge or consolidation: its dry run, then each item's result.
 *
 * @property int $id
 * @property string $type
 * @property string $status
 */
class OperationRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_operations}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
