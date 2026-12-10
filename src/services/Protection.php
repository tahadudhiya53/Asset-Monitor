<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ExternalUse;
use Tahadudhiya\AssetMonitor\enums\ProtectionType;
use Tahadudhiya\AssetMonitor\events\ProtectionCheckEvent;
use Tahadudhiya\AssetMonitor\helpers\ProtectionMatcher;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\ProtectionRecord;
use yii\base\Component;
use yii\base\InvalidArgumentException;

/**
 * Protection rules: the only writer of `assetmonitor_protections`.
 *
 * A protected asset is never eligible for cleanup while a rule matches it. Cleanup always checks
 * the rules again on the server, immediately before acting ({@see protectionFor()}), whatever the
 * cached `isProtected` flag says. Other code can protect assets too, through
 * {@see EVENT_CHECK_PROTECTION}.
 */
class Protection extends Component
{
    /** @event ProtectionCheckEvent Protect an asset by your own rules. */
    public const EVENT_CHECK_PROTECTION = 'checkProtection';

    /** @var list<array<string, mixed>>|null */
    private ?array $rules = null;

    /**
     * Active rules (enabled and not expired).
     *
     * @return list<array<string, mixed>>
     */
    public function activeRules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $rows = (new Query())
            ->from(ProtectionRecord::TABLE)
            ->where(['enabled' => true])
            ->andWhere(['or', ['expiresAt' => null], ['>', 'expiresAt', Db::prepareDateForDb(new DateTime())]])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        return $this->rules = array_map(static function(array $row): array {
            $row['expiresAt'] = $row['expiresAt'] !== null ? DateTimeHelper::toDateTime($row['expiresAt']) ?: null : null;
            $row['assetId'] = $row['assetId'] !== null ? (int)$row['assetId'] : null;
            $row['volumeId'] = $row['volumeId'] !== null ? (int)$row['volumeId'] : null;
            $row['enabled'] = (bool)$row['enabled'];

            return $row;
        }, $rows);
    }

    public function reset(): void
    {
        $this->rules = null;
    }

    /**
     * The first rule protecting an asset described by its facts, or null.
     *
     * @param array{id: int, volumeId: int, volumeHandle: string, folderPath: string, filename: string} $facts
     * @return array<string, mixed>|null
     */
    public function matchingRule(array $facts): ?array
    {
        $now = new DateTime();

        foreach ($this->activeRules() as $rule) {
            if (ProtectionMatcher::matches($rule, $facts, $now)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Why an asset is protected right now (rules and other code), or null. What cleanup checks.
     */
    public function protectionFor(Asset $asset): ?string
    {
        $this->reset();
        $rule = $this->matchingRule(self::facts($asset));

        if ($rule !== null) {
            return $this->describe($rule);
        }

        $event = new ProtectionCheckEvent(['asset' => $asset]);

        if ($this->hasEventHandlers(self::EVENT_CHECK_PROTECTION)) {
            $this->trigger(self::EVENT_CHECK_PROTECTION, $event);
        }

        return $event->protection !== null && trim($event->protection) !== '' ? mb_substr(trim($event->protection), 0, 255) : null;
    }

    /**
     * @return array{id: int, volumeId: int, volumeHandle: string, folderPath: string, filename: string}
     */
    public static function facts(Asset $asset): array
    {
        return [
            'id' => (int)$asset->id,
            'volumeId' => (int)$asset->volumeId,
            'volumeHandle' => (string)$asset->getVolume()->handle,
            'folderPath' => (string)$asset->folderPath,
            'filename' => (string)$asset->getFilename(),
        ];
    }

    /** A rule as people read it. */
    public function describe(array $rule): string
    {
        $type = ProtectionType::tryFrom((string)$rule['type']);
        $value = match ($type) {
            ProtectionType::ASSET => Craft::t('asset-monitor', 'this asset'),
            ProtectionType::VOLUME => Craft::$app->getVolumes()->getVolumeById((int)$rule['volumeId'])->name ?? '?',
            ProtectionType::FOLDER => (Craft::$app->getVolumes()->getVolumeById((int)$rule['volumeId'])->name ?? '?') . ' / ' . ($rule['pattern'] ?: '/'),
            default => (string)$rule['pattern'],
        };
        $category = ExternalUse::tryFrom((string)$rule['category']) ?? ExternalUse::GENERAL;
        $text = ($type?->label() ?? '?') . ': ' . $value . ' — ' . $category->label();

        return $rule['reason'] ? $text . ' (' . mb_substr((string)$rule['reason'], 0, 120) . ')' : $text;
    }

    /**
     * Adds a rule.
     *
     * @param array{type: string, assetId?: int|null, volumeId?: int|null, folderId?: int|null, pattern?: string|null, category?: string|null, reason?: string|null, expiresAt?: DateTime|null} $values
     * @throws InvalidArgumentException when the values don't make a valid rule.
     */
    public function add(array $values, ?User $user): int
    {
        $row = $this->validate($values);
        $row['createdById'] = $user?->id;
        $row['updatedById'] = $user?->id;
        Db::insert(ProtectionRecord::TABLE, $row);
        $id = (int)Craft::$app->getDb()->getLastInsertID(ProtectionRecord::TABLE);
        $this->afterChange();
        AssetMonitor::getInstance()->getAuditLog()->log('protection.added', 'success', Craft::t('asset-monitor', 'Protection added: {rule}', ['rule' => $this->describe($row)]), ['ruleId' => $id, 'type' => $row['type']], assetId: $row['assetId'], volumeId: $row['volumeId'], user: $user);

        return $id;
    }

    /**
     * Changes a rule's reason, category, expiry or whether it is on.
     *
     * @param array{category?: string|null, reason?: string|null, expiresAt?: DateTime|null, enabled?: bool} $values
     */
    public function update(int $id, array $values, ?User $user): void
    {
        $rule = (new Query())->from(ProtectionRecord::TABLE)->where(['id' => $id])->one() ?: throw new InvalidArgumentException('The rule doesn’t exist.');
        $changes = [];

        if (array_key_exists('category', $values)) {
            $changes['category'] = (ExternalUse::tryFrom((string)$values['category']) ?? throw new InvalidArgumentException('Unknown category.'))->value;
        }

        if (array_key_exists('reason', $values)) {
            $changes['reason'] = $values['reason'] !== null ? mb_substr(trim((string)$values['reason']), 0, 2000) : null;
        }

        if (array_key_exists('expiresAt', $values)) {
            $changes['expiresAt'] = $values['expiresAt'] !== null ? Db::prepareDateForDb($values['expiresAt']) : null;
        }

        if (array_key_exists('enabled', $values)) {
            $changes['enabled'] = (bool)$values['enabled'];
        }

        $changes['updatedById'] = $user?->id;
        Db::update(ProtectionRecord::TABLE, $changes, ['id' => $id]);
        $this->afterChange();
        AssetMonitor::getInstance()->getAuditLog()->log('protection.updated', 'success', Craft::t('asset-monitor', 'Protection changed: {rule}', ['rule' => $this->describe(array_merge($rule, $changes))]), ['ruleId' => $id] + array_diff_key($changes, ['updatedById' => true]), assetId: $rule['assetId'] !== null ? (int)$rule['assetId'] : null, user: $user);
    }

    public function remove(int $id, ?User $user): void
    {
        $rule = (new Query())->from(ProtectionRecord::TABLE)->where(['id' => $id])->one();

        if (!$rule) {
            return;
        }

        Db::delete(ProtectionRecord::TABLE, ['id' => $id]);
        $this->afterChange();
        AssetMonitor::getInstance()->getAuditLog()->log('protection.removed', 'success', Craft::t('asset-monitor', 'Protection removed: {rule}', ['rule' => $this->describe($rule)]), ['ruleId' => $id], assetId: $rule['assetId'] !== null ? (int)$rule['assetId'] : null, user: $user);
    }

    /**
     * Protects assets one by one (one rule each), skipping those already protected by an asset rule.
     *
     * @param list<int> $assetIds
     * @return int How many rules were added.
     */
    public function protectAssets(array $assetIds, string $category, ?string $reason, ?DateTime $expiresAt, ?User $user): int
    {
        $existing = array_map('intval', (new Query())->select(['assetId'])->from(ProtectionRecord::TABLE)->where(['type' => ProtectionType::ASSET->value, 'assetId' => $assetIds, 'enabled' => true])->column());
        $added = 0;

        foreach (array_diff($assetIds, $existing) as $assetId) {
            $this->add(['type' => ProtectionType::ASSET->value, 'assetId' => $assetId, 'category' => $category, 'reason' => $reason, 'expiresAt' => $expiresAt], $user);
            $added++;
        }

        return $added;
    }

    /**
     * Removes the asset rules of these assets. Rules covering volumes, folders or patterns stay.
     *
     * @param list<int> $assetIds
     */
    public function unprotectAssets(array $assetIds, ?User $user): int
    {
        $ids = (new Query())->select(['id'])->from(ProtectionRecord::TABLE)->where(['type' => ProtectionType::ASSET->value, 'assetId' => $assetIds])->column();

        foreach ($ids as $id) {
            $this->remove((int)$id, $user);
        }

        return count($ids);
    }

    /**
     * Rules for the Protected Assets page.
     */
    public function listQuery(?User $user): Query
    {
        $volumeIds = AssetMonitor::getInstance()->getAccess()->viewableVolumeIds($user);

        return (new Query())
            ->from(['rules' => ProtectionRecord::TABLE])
            ->leftJoin(['assets' => Table::ASSETS], '[[assets.id]] = [[rules.assetId]]')
            ->where(['or', ['rules.volumeId' => null, 'rules.assetId' => null], ['rules.volumeId' => $volumeIds ?: [0]], ['assets.volumeId' => $volumeIds ?: [0]]]);
    }

    /**
     * Refreshes the cached `isProtected` flag of every asset (after a rule changes). Cleanup never
     * relies on the flag; lists and totals do.
     */
    public function refreshFlags(): void
    {
        $this->reset();
        $volumes = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            $volumes[(int)$volume->id] = (string)$volume->handle;
        }

        $after = 0;

        do {
            $rows = (new Query())
                ->select(['am.assetId', 'am.isProtected', 'assets.volumeId', 'assets.filename', 'folderPath' => 'folders.path'])
                ->from(['am' => AssetRecord::TABLE])
                ->innerJoin(['assets' => Table::ASSETS], '[[assets.id]] = [[am.assetId]]')
                ->leftJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
                ->where(['>', 'am.assetId', $after])
                ->orderBy(['am.assetId' => SORT_ASC])
                ->limit(1000)
                ->all();
            $on = [];
            $off = [];

            foreach ($rows as $row) {
                $protected = $this->matchingRule([
                    'id' => (int)$row['assetId'],
                    'volumeId' => (int)$row['volumeId'],
                    'volumeHandle' => $volumes[(int)$row['volumeId']] ?? '',
                    'folderPath' => (string)($row['folderPath'] ?? ''),
                    'filename' => (string)$row['filename'],
                ]) !== null;

                if ($protected !== (bool)$row['isProtected']) {
                    if ($protected) {
                        $on[] = (int)$row['assetId'];
                    } else {
                        $off[] = (int)$row['assetId'];
                    }
                }

                $after = (int)$row['assetId'];
            }

            if ($on !== []) {
                Db::update(AssetRecord::TABLE, ['isProtected' => true], ['assetId' => $on], [], false);
            }

            if ($off !== []) {
                Db::update(AssetRecord::TABLE, ['isProtected' => false], ['assetId' => $off], [], false);
            }
        } while ($rows !== []);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function validate(array $values): array
    {
        $type = ProtectionType::tryFrom((string)($values['type'] ?? '')) ?? throw new InvalidArgumentException(Craft::t('asset-monitor', 'Choose what to protect.'));
        $category = ExternalUse::tryFrom((string)($values['category'] ?? ExternalUse::GENERAL->value)) ?? throw new InvalidArgumentException(Craft::t('asset-monitor', 'Choose a reason category.'));
        $row = [
            'type' => $type->value,
            'assetId' => null,
            'volumeId' => null,
            'folderId' => null,
            'pattern' => null,
            'category' => $category->value,
            'reason' => isset($values['reason']) && trim((string)$values['reason']) !== '' ? mb_substr(trim((string)$values['reason']), 0, 2000) : null,
            'expiresAt' => isset($values['expiresAt']) && $values['expiresAt'] instanceof DateTime ? Db::prepareDateForDb($values['expiresAt']) : null,
            'enabled' => true,
        ];

        if ($row['expiresAt'] !== null && $values['expiresAt'] <= new DateTime()) {
            throw new InvalidArgumentException(Craft::t('asset-monitor', 'The expiry date must be in the future.'));
        }

        switch ($type) {
            case ProtectionType::ASSET:
                $asset = Asset::find()->id((int)($values['assetId'] ?? 0))->status(null)->site('*')->one() ?? throw new InvalidArgumentException(Craft::t('asset-monitor', 'The asset doesn’t exist.'));
                $row['assetId'] = (int)$asset->id;
                $row['volumeId'] = (int)$asset->volumeId;
                break;
            case ProtectionType::VOLUME:
                $volume = Craft::$app->getVolumes()->getVolumeById((int)($values['volumeId'] ?? 0)) ?? throw new InvalidArgumentException(Craft::t('asset-monitor', 'Choose a volume.'));
                $row['volumeId'] = (int)$volume->id;
                break;
            case ProtectionType::FOLDER:
                $folder = Craft::$app->getAssets()->getFolderById((int)($values['folderId'] ?? 0)) ?? throw new InvalidArgumentException(Craft::t('asset-monitor', 'Choose a folder.'));
                $row['volumeId'] = (int)$folder->volumeId;
                $row['folderId'] = (int)$folder->id;
                $row['pattern'] = (string)($folder->path ?? '');
                break;
            default:
                $pattern = trim((string)($values['pattern'] ?? ''));

                if (!ProtectionMatcher::validPattern($type, $pattern)) {
                    throw new InvalidArgumentException(Craft::t('asset-monitor', 'Enter a valid pattern.'));
                }

                $row['pattern'] = $pattern;
        }

        return $row;
    }

    private function afterChange(): void
    {
        $this->reset();

        // Lists show protection from the cached flag: refresh it now for small libraries, or in the queue.
        if ((int)(new Query())->from(AssetRecord::TABLE)->count() <= 5000) {
            $this->refreshFlags();
        } else {
            \craft\helpers\Queue::push(new \Tahadudhiya\AssetMonitor\jobs\RefreshProtectionJob());
        }
    }
}
