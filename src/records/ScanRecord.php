<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One scan run, with its progress, the state of each detector and its totals.
 *
 * @property int $id
 * @property string $type
 * @property string $status
 * @property string $phase
 */
class ScanRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_scans}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
