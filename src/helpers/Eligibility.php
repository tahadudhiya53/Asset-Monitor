<?php

namespace Tahadudhiya\AssetMonitor\helpers;

use Craft;
use DateTimeInterface;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;

/**
 * The cleanup rules: given the facts about one asset, every reason it may not be moved to the
 * recycle bin. Pure, so the rules are tested apart from the code that gathers the facts. An asset
 * is eligible only when this returns nothing.
 *
 * None of these can be relaxed by a setting: the settings can only make the age and scan-age
 * limits stricter, within their validated ranges.
 */
final class Eligibility
{
    public const CLEANUP_DISABLED = 'cleanup-disabled';
    public const NO_PERMISSION = 'no-permission';
    public const NOT_FOUND = 'not-found';
    public const IN_RECYCLE_BIN = 'in-recycle-bin';
    public const NOT_SCANNED = 'not-scanned';
    public const NOT_UNUSED = 'not-unused';
    public const DETECTORS_INCOMPLETE = 'detectors-incomplete';
    public const STALE = 'stale';
    public const SCAN_TOO_OLD = 'scan-too-old';
    public const CHANGED = 'changed';
    public const USED_NOW = 'used-now';
    public const PROTECTED = 'protected';
    public const TOO_RECENT = 'too-recent';
    public const FILE_INACCESSIBLE = 'file-inaccessible';
    public const BACKUP_UNAVAILABLE = 'backup-unavailable';
    public const SOURCES_CHANGED = 'sources-changed';
    public const LOCKED = 'locked';

    /**
     * @param array{
     *     cleanupEnabled: bool,
     *     canDelete: bool,
     *     exists: bool,
     *     inRecycleBin: bool,
     *     usageStatus: UsageStatus|null,
     *     detectorsComplete: bool,
     *     stale: bool,
     *     dateScanned: DateTimeInterface|null,
     *     maxScanAgeHours: int,
     *     changedSinceScan: bool,
     *     currentUses: list<string>,
     *     protection: string|null,
     *     dateCreated: DateTimeInterface|null,
     *     minAgeDays: int,
     *     fileAccessible: bool,
     *     fileProblem?: string|null,
     *     backupProblem: string|null,
     *     sourcesChanged: bool,
     *     locked: bool,
     *     now: DateTimeInterface,
     * } $facts
     * @return array<string, string> Reason code => explanation.
     */
    public static function blockers(array $facts): array
    {
        $blockers = [];
        $now = $facts['now'];

        if (!$facts['cleanupEnabled']) {
            $blockers[self::CLEANUP_DISABLED] = Craft::t('asset-monitor', 'Cleanup is turned off in the settings.');
        }

        if (!$facts['canDelete']) {
            $blockers[self::NO_PERMISSION] = Craft::t('asset-monitor', 'You don’t have permission to delete this asset.');
        }

        if (!$facts['exists']) {
            $blockers[self::NOT_FOUND] = Craft::t('asset-monitor', 'The asset no longer exists.');

            return $blockers;
        }

        if ($facts['inRecycleBin']) {
            $blockers[self::IN_RECYCLE_BIN] = Craft::t('asset-monitor', 'The asset is already in the recycle bin.');
        }

        if ($facts['locked']) {
            $blockers[self::LOCKED] = Craft::t('asset-monitor', 'Another operation is changing this asset.');
        }

        if ($facts['usageStatus'] === null || $facts['usageStatus'] === UsageStatus::NOT_SCANNED || $facts['dateScanned'] === null) {
            $blockers[self::NOT_SCANNED] = Craft::t('asset-monitor', 'No completed scan has looked at it.');
        } elseif ($facts['usageStatus'] !== UsageStatus::UNUSED) {
            $blockers[self::NOT_UNUSED] = Craft::t('asset-monitor', 'It is classified as {status}, not potentially unused.', ['status' => $facts['usageStatus']->label()]);
        }

        if (!$facts['detectorsComplete']) {
            $blockers[self::DETECTORS_INCOMPLETE] = Craft::t('asset-monitor', 'Not every usage check completed for it.');
        }

        if ($facts['stale']) {
            $blockers[self::STALE] = Craft::t('asset-monitor', 'Content changed since it was scanned. Rescan it first.');
        }

        if ($facts['dateScanned'] !== null && !ScanFreshness::isFresh($facts['dateScanned'], $facts['maxScanAgeHours'], $now)) {
            $blockers[self::SCAN_TOO_OLD] = Craft::t('asset-monitor', 'Its scan is older than {hours, number} hours. Rescan it first.', ['hours' => $facts['maxScanAgeHours']]);
        }

        if ($facts['changedSinceScan']) {
            $blockers[self::CHANGED] = Craft::t('asset-monitor', 'The asset changed after it was scanned. Rescan it first.');
        }

        if ($facts['sourcesChanged']) {
            $blockers[self::SOURCES_CHANGED] = Craft::t('asset-monitor', 'Templates or source files changed since the last scan. Run a scan first.');
        }

        if ($facts['currentUses'] !== []) {
            $blockers[self::USED_NOW] = Craft::t('asset-monitor', 'It is referenced now: {uses}.', ['uses' => implode(', ', $facts['currentUses'])]);
        }

        if ($facts['protection'] !== null) {
            $blockers[self::PROTECTED] = Craft::t('asset-monitor', 'It is protected: {rule}.', ['rule' => $facts['protection']]);
        }

        if ($facts['dateCreated'] === null || !Retention::olderThan($facts['dateCreated'], $facts['minAgeDays'], $now)) {
            $blockers[self::TOO_RECENT] = Craft::t('asset-monitor', 'It was uploaded less than {days, number} {days, plural, =1{day} other{days}} ago.', ['days' => $facts['minAgeDays']]);
        }

        if (!$facts['fileAccessible']) {
            $blockers[self::FILE_INACCESSIBLE] = $facts['fileProblem'] ?? Craft::t('asset-monitor', 'Its file can’t be reached, so it can’t be backed up.');
        }

        if ($facts['backupProblem'] !== null) {
            $blockers[self::BACKUP_UNAVAILABLE] = $facts['backupProblem'];
        }

        return $blockers;
    }
}
