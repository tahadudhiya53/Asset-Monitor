<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * An element saved or deleted since usage was last looked at, waiting for the changes scan.
 *
 * @property int $id
 * @property int $elementId
 */
class ChangeRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_changes}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
