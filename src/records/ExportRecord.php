<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One generated export file, kept privately until it expires.
 *
 * @property int $id
 * @property string $type
 * @property string $status
 */
class ExportRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_exports}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
