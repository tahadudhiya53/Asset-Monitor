<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * A problem that belongs to a file or reference, not an asset: unindexed files, unresolved references, storage errors.
 *
 * @property int $id
 * @property string $issueKey
 * @property string $type
 */
class IssueRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_issues}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
