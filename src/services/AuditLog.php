<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use Tahadudhiya\AssetMonitor\records\AuditLogRecord;
use yii\base\Component;

/**
 * The audit log: the only writer of `assetmonitor_audit_log`. Entries are only ever added, and
 * only removed by age ({@see prune()}); nothing in the control panel edits or deletes them.
 *
 * Entries never hold passwords, credentials, signed URLs or file contents: details are limited to
 * IDs, names, sizes, counts and reasons.
 */
class AuditLog extends Component
{
    public const SCAN_STARTED = 'scan.started';
    public const SCAN_COMPLETED = 'scan.completed';
    public const SCAN_FAILED = 'scan.failed';
    public const SCAN_CANCELLED = 'scan.cancelled';
    public const PROTECTION_ADDED = 'protection.added';
    public const PROTECTION_REMOVED = 'protection.removed';
    public const PROTECTION_UPDATED = 'protection.updated';
    public const CLEANUP_PREVIEW = 'cleanup.preview';
    public const CLEANUP_ITEM = 'cleanup.item';
    public const CLEANUP_COMPLETED = 'cleanup.completed';
    public const RESTORE_ITEM = 'restore.item';
    public const PURGE_ITEM = 'purge.item';
    public const CONSOLIDATION = 'consolidation';
    public const UNINDEXED_REMOVED = 'unindexed.removed';
    public const SNAPSHOT = 'snapshot';
    public const EXPORT = 'export';
    public const BACKUP_DOWNLOAD = 'backup.download';
    public const SETTINGS_SAVED = 'settings.saved';
    public const MAINTENANCE = 'maintenance';
    public const RECOVERY = 'recovery';

    /** Keys never written to details, whatever a caller passes. */
    private const SECRET_KEYS = ['password', 'secret', 'token', 'key', 'credential', 'signature', 'authorization', 'cookie'];

    /**
     * @param array<string, mixed> $details
     */
    public function log(
        string $action,
        string $status,
        string $message,
        array $details = [],
        ?int $assetId = null,
        ?int $volumeId = null,
        ?int $operationId = null,
        ?int $scanId = null,
        ?int $bytes = null,
        ?User $user = null,
    ): void {
        $user ??= self::currentUser();

        try {
            Db::insert(AuditLogRecord::TABLE, [
                'action' => mb_substr($action, 0, 48),
                'status' => mb_substr($status, 0, 16),
                'userId' => $user?->id,
                'userName' => $user !== null ? mb_substr((string)($user->getName() ?: $user->username), 0, 255) : null,
                'assetId' => $assetId,
                'volumeId' => $volumeId,
                'operationId' => $operationId,
                'scanId' => $scanId,
                'bytes' => $bytes,
                'message' => mb_substr($message, 0, 500),
                'details' => $details === [] ? null : Json::encode(self::clean($details)),
            ]);
        } catch (\Throwable $exception) {
            // The log must never be why an operation fails; Craft's own log keeps the entry.
            Craft::error(sprintf('Asset Monitor could not write an audit log entry (%s: %s): %s', $action, $message, $exception->getMessage()), __METHOD__);
        }
    }

    /**
     * @param array{action?: string|null, status?: string|null, userId?: int|null, volumeId?: int|null, from?: DateTime|null, to?: DateTime|null, operationId?: int|null, assetId?: int|null} $filters
     */
    public function query(array $filters = []): Query
    {
        $query = (new Query())->from(['log' => AuditLogRecord::TABLE]);

        if (!empty($filters['action'])) {
            $query->andWhere(['like', 'log.action', $filters['action'] . '%', false]);
        }

        foreach (['status', 'userId', 'volumeId', 'operationId', 'assetId'] as $column) {
            if (isset($filters[$column]) && $filters[$column] !== '') {
                $query->andWhere(["log.$column" => $filters[$column]]);
            }
        }

        if (!empty($filters['from'])) {
            $query->andWhere(['>=', 'log.dateCreated', Db::prepareDateForDb($filters['from'])]);
        }

        if (!empty($filters['to'])) {
            $query->andWhere(['<', 'log.dateCreated', Db::prepareDateForDb($filters['to'])]);
        }

        return $query;
    }

    /**
     * Removes entries older than the retention period. 0 keeps everything.
     */
    public function prune(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        $before = DateTimeHelper::currentUTCDateTime()->modify("-$days days");

        return Db::delete(AuditLogRecord::TABLE, ['<', 'dateCreated', Db::prepareDateForDb($before)]);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function users(): array
    {
        return array_map(static fn(array $row): array => ['id' => (int)$row['userId'], 'name' => (string)$row['userName']], (new Query())
            ->select(['userId', 'userName' => 'MAX([[userName]])'])
            ->from(AuditLogRecord::TABLE)
            ->where(['not', ['userId' => null]])
            ->groupBy(['userId'])
            ->orderBy(['userName' => SORT_ASC])
            ->limit(500)
            ->all());
    }

    /**
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private static function clean(array $details): array
    {
        foreach ($details as $key => $value) {
            foreach (self::SECRET_KEYS as $secret) {
                if (stripos((string)$key, $secret) !== false) {
                    unset($details[$key]);
                    continue 2;
                }
            }

            if (is_array($value)) {
                $details[$key] = self::clean($value);
            } elseif (is_string($value)) {
                // Never a signed or credentialed URL: query strings and user info are dropped.
                $details[$key] = mb_substr(preg_replace('#(https?://)[^/@\s]+@#i', '$1', preg_replace('#(https?://[^\s?]+)\?\S*#i', '$1', $value) ?? $value) ?? $value, 0, 1000);
            }
        }

        return $details;
    }

    private static function currentUser(): ?User
    {
        try {
            return Craft::$app->has('user', true) ? Craft::$app->getUser()->getIdentity() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
