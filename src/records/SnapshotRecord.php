<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * Storage totals on one day, for growth charts.
 *
 * @property int $id
 * @property string $dateTaken
 */
class SnapshotRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_snapshots}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
