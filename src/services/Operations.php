<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use Tahadudhiya\AssetMonitor\enums\OperationStatus;
use Tahadudhiya\AssetMonitor\enums\OperationType;
use Tahadudhiya\AssetMonitor\records\OperationRecord;
use yii\base\Component;

/**
 * Cleanup, restore, purge and consolidation operations: the only writer of
 * `assetmonitor_operations`. Each starts as a dry run listing every item's eligibility; only that
 * exact dry run can be confirmed, once, by the person who made it, before it expires.
 */
class Operations extends Component
{
    /** Minutes a dry run can be confirmed in. */
    public const PREVIEW_MINUTES = 30;

    /**
     * @param list<int|string> $targets
     * @param list<array<string, mixed>> $items
     * @return array{id: int, token: string}
     */
    public function createPreview(OperationType $type, array $targets, array $items, ?User $user, ?string $reason = null, int $bytes = 0): array
    {
        // Older dry runs of this person and type can't be confirmed any more.
        Db::update(OperationRecord::TABLE, ['status' => OperationStatus::EXPIRED->value], ['type' => $type->value, 'status' => OperationStatus::PREVIEW->value, 'userId' => $user?->id]);

        $secret = StringHelper::randomString(32);
        Db::insert(OperationRecord::TABLE, [
            'type' => $type->value,
            'status' => OperationStatus::PREVIEW->value,
            'dryRun' => true,
            'userId' => $user?->id,
            'userName' => $user !== null ? mb_substr((string)($user->getName() ?: $user->username), 0, 255) : null,
            'targets' => Json::encode($targets),
            'items' => Json::encode($items),
            'totalItems' => count($items),
            'bytes' => $bytes,
            'reason' => $reason !== null ? mb_substr($reason, 0, 2000) : null,
            'expiresAt' => Db::prepareDateForDb((new DateTime())->modify('+' . self::PREVIEW_MINUTES . ' minutes')),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(OperationRecord::TABLE);
        $token = self::token($id, $targets, $secret);
        Db::update(OperationRecord::TABLE, ['token' => sha1($token)], ['id' => $id]);

        return ['id' => $id, 'token' => $token];
    }

    private static function token(int $id, array $targets, string $secret): string
    {
        return hash_hmac('sha1', $id . '|' . implode(',', $targets), $secret . Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Claims a dry run for running: only once, only by its maker (or an admin), only in time, and
     * only with its token. Returns the operation, or a reason it can't run.
     *
     * @return array{operation: array<string, mixed>|null, error: string|null}
     */
    public function claim(int $id, string $token, OperationType $type, ?User $user): array
    {
        $operation = $this->get($id);

        if ($operation === null || $operation['type'] !== $type->value) {
            return ['operation' => null, 'error' => Craft::t('asset-monitor', 'The dry run doesn’t exist.')];
        }

        if ($user !== null && !$user->admin && (int)$operation['userId'] !== (int)$user->id) {
            return ['operation' => null, 'error' => Craft::t('asset-monitor', 'Only the person who made the dry run can confirm it.')];
        }

        if ($operation['status'] !== OperationStatus::PREVIEW->value) {
            return ['operation' => $operation, 'error' => Craft::t('asset-monitor', 'This dry run was already confirmed or has expired.')];
        }

        if ($operation['token'] === null || !hash_equals((string)$operation['token'], sha1($token))) {
            return ['operation' => null, 'error' => Craft::t('asset-monitor', 'The confirmation doesn’t match this dry run.')];
        }

        if (strtotime((string)$operation['expiresAt'] . ' UTC') < time()) {
            Db::update(OperationRecord::TABLE, ['status' => OperationStatus::EXPIRED->value], ['id' => $id]);

            return ['operation' => null, 'error' => Craft::t('asset-monitor', 'The dry run expired. Make a new one.')];
        }

        // Only one request wins: the status changes only while it is still a preview.
        $claimed = Db::update(OperationRecord::TABLE, [
            'status' => OperationStatus::RUNNING->value,
            'dryRun' => false,
            'startedAt' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $id, 'status' => OperationStatus::PREVIEW->value]);

        if ($claimed !== 1) {
            return ['operation' => $this->get($id), 'error' => Craft::t('asset-monitor', 'This dry run was already confirmed.')];
        }

        return ['operation' => $this->get($id), 'error' => null];
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    public function finish(int $id, array $items, int $bytes, ?string $error = null): OperationStatus
    {
        $counts = ['success' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($items as $item) {
            $result = (string)($item['result'] ?? 'skipped');

            if (isset($counts[$result])) {
                $counts[$result]++;
            } else {
                $counts['skipped']++;
            }
        }

        $status = match (true) {
            $error !== null && $counts['success'] === 0 => OperationStatus::FAILED,
            $counts['failed'] === 0 && $counts['skipped'] === 0 => OperationStatus::COMPLETED,
            $counts['success'] === 0 => OperationStatus::FAILED,
            default => OperationStatus::PARTIAL,
        };

        Db::update(OperationRecord::TABLE, [
            'status' => $status->value,
            'items' => Json::encode($items),
            'succeeded' => $counts['success'],
            'failed' => $counts['failed'],
            'skipped' => $counts['skipped'],
            'bytes' => $bytes,
            'error' => $error,
            'completedAt' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $id]);

        return $status;
    }

    /**
     * Saves progress while running, so the page can show it and an interruption loses nothing.
     *
     * @param list<array<string, mixed>> $items
     */
    public function progress(int $id, array $items): void
    {
        Db::update(OperationRecord::TABLE, ['items' => Json::encode($items)], ['id' => $id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array
    {
        $row = (new Query())->from(OperationRecord::TABLE)->where(['id' => $id])->one();

        if (!$row) {
            return null;
        }

        $row['targets'] = (array)(Json::decodeIfJson((string)$row['targets']) ?: []);
        $row['items'] = (array)(Json::decodeIfJson((string)$row['items']) ?: []);

        return $row;
    }

    /**
     * @param array{type?: string|null, status?: string|null, userId?: int|null, from?: DateTime|null, to?: DateTime|null} $filters
     */
    public function listQuery(array $filters = []): Query
    {
        $query = (new Query())->from(OperationRecord::TABLE)->where(['not', ['status' => [OperationStatus::PREVIEW->value, OperationStatus::EXPIRED->value]]]);

        foreach (['type', 'status', 'userId'] as $column) {
            if (!empty($filters[$column])) {
                $query->andWhere([$column => $filters[$column]]);
            }
        }

        if (!empty($filters['from'])) {
            $query->andWhere(['>=', 'dateCreated', Db::prepareDateForDb($filters['from'])]);
        }

        if (!empty($filters['to'])) {
            $query->andWhere(['<', 'dateCreated', Db::prepareDateForDb($filters['to'])]);
        }

        return $query;
    }

    /** Running operations that stopped (a dead worker) are failed, so their items can be retried. */
    public function failInterrupted(): int
    {
        return Db::update(OperationRecord::TABLE, ['status' => OperationStatus::FAILED->value, 'error' => Craft::t('asset-monitor', 'Interrupted. Items not marked done were not changed, or were recovered.')], [
            'and',
            ['status' => OperationStatus::RUNNING->value],
            ['<', 'dateUpdated', Db::prepareDateForDb((new DateTime())->modify('-2 hours'))],
        ]);
    }
}
