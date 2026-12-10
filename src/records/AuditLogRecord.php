<?php

namespace Tahadudhiya\AssetMonitor\records;

use craft\db\ActiveRecord;

/**
 * One audit log entry. Written once, never changed: only pruned by age.
 *
 * @property int $id
 * @property string $action
 */
class AuditLogRecord extends ActiveRecord
{
    public const TABLE = '{{%assetmonitor_audit_log}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
