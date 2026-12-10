<?php

namespace Tahadudhiya\AssetMonitor\Tests\unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\Reason;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;
use Tahadudhiya\AssetMonitor\helpers\Classifier;
use Tahadudhiya\AssetMonitor\helpers\Eligibility;
use Tahadudhiya\AssetMonitor\helpers\Retention;
use Tahadudhiya\AssetMonitor\helpers\ScanFreshness;

/**
 * The classification and cleanup rules, apart from the code that gathers their facts.
 */
class ClassificationTest extends TestCase
{
    private static function e(string $type, string $state, string $confidence = 'high', string $method = 'relation'): array
    {
        return ['sourceType' => $type, 'sourceState' => $state, 'confidence' => $confidence, 'method' => $method];
    }

    /**
     * @return iterable<string, array{list<array<string, string>>, FileStatus, list<string>, list<string>, ?string, UsageStatus, Reason}>
     */
    public static function cases(): iterable
    {
        yield 'no evidence' => [[], FileStatus::OK, [], [], null, UsageStatus::UNUSED, Reason::NO_USAGE];
        yield 'live relation' => [[self::e('relation', 'live')], FileStatus::OK, [], [], null, UsageStatus::USED, Reason::USED];
        yield 'live template, medium' => [[self::e('template', 'live', 'medium', 'asset-url')], FileStatus::OK, [], [], null, UsageStatus::USED, Reason::USED];
        yield 'used even when a detector failed' => [[self::e('relation', 'live')], FileStatus::OK, ['Field content'], [], null, UsageStatus::USED, Reason::USED];
        yield 'used even when the file is missing' => [[self::e('content', 'live')], FileStatus::MISSING, [], [], null, UsageStatus::USED, Reason::USED];
        yield 'draft only' => [[self::e('relation', 'draft')], FileStatus::OK, [], [], null, UsageStatus::DRAFT_ONLY, Reason::DRAFT_ONLY];
        yield 'revision only' => [[self::e('relation', 'revision')], FileStatus::OK, [], [], null, UsageStatus::REVISION_ONLY, Reason::REVISION_ONLY];
        yield 'draft and revision' => [[self::e('relation', 'revision'), self::e('content', 'draft')], FileStatus::OK, [], [], null, UsageStatus::DRAFT_ONLY, Reason::DRAFT_ONLY];
        yield 'trashed only' => [[self::e('relation', 'trashed')], FileStatus::OK, [], [], null, UsageStatus::UNCERTAIN, Reason::TRASHED_ONLY];
        yield 'low confidence only' => [[self::e('template', 'live', 'low', 'filename')], FileStatus::OK, [], [], null, UsageStatus::UNCERTAIN, Reason::LOW_CONFIDENCE];
        yield 'dynamic query' => [[], FileStatus::OK, [], [], 'templates/a.twig:3', UsageStatus::UNCERTAIN, Reason::DYNAMIC_REFERENCE];
        yield 'detector failed' => [[], FileStatus::OK, ['Field content'], [], null, UsageStatus::UNCERTAIN, Reason::DETECTOR_INCOMPLETE];
        yield 'detector turned off' => [[], FileStatus::OK, [], ['Templates'], null, UsageStatus::UNCERTAIN, Reason::DETECTOR_DISABLED];
        yield 'permission problem' => [[], FileStatus::PERMISSION, [], [], null, UsageStatus::UNCERTAIN, Reason::FILE_INACCESSIBLE];
        yield 'remote storage error' => [[], FileStatus::REMOTE_ERROR, [], [], null, UsageStatus::UNCERTAIN, Reason::FILE_INACCESSIBLE];
        yield 'network failure' => [[], FileStatus::TEMPORARY, [], [], null, UsageStatus::UNCERTAIN, Reason::FILE_INACCESSIBLE];
        yield 'unknown file status' => [[], FileStatus::UNKNOWN, [], [], null, UsageStatus::UNCERTAIN, Reason::FILE_INACCESSIBLE];
        yield 'confirmed missing, no use' => [[], FileStatus::MISSING, [], [], null, UsageStatus::UNUSED, Reason::NO_USAGE];
        yield 'draft beats a failed detector? no: failure first' => [[self::e('relation', 'draft')], FileStatus::OK, ['Relation fields'], [], null, UsageStatus::UNCERTAIN, Reason::DETECTOR_INCOMPLETE];
    }

    #[DataProvider('cases')]
    public function testClassification(array $evidence, FileStatus $file, array $incomplete, array $disabled, ?string $dynamic, UsageStatus $status, Reason $reason): void
    {
        $result = Classifier::classify(true, $evidence, $file, $incomplete, $disabled, $dynamic);

        self::assertSame($status, $result['status']);
        self::assertSame($reason, $result['reason']);
    }

    public function testNotScannedIsNeverUnused(): void
    {
        self::assertSame(UsageStatus::NOT_SCANNED, Classifier::classify(false, [], FileStatus::OK)['status']);
    }

    public function testCountsLiveUsesSeparately(): void
    {
        $result = Classifier::classify(true, [self::e('relation', 'live'), self::e('content', 'live'), self::e('relation', 'draft')], FileStatus::OK);

        self::assertSame(3, $result['usageCount']);
        self::assertSame(2, $result['liveUsageCount']);
    }

    /** @return array<string, mixed> */
    private static function eligibleFacts(array $override = []): array
    {
        $now = new DateTimeImmutable('2026-06-01 12:00:00');

        return $override + [
            'cleanupEnabled' => true,
            'canDelete' => true,
            'exists' => true,
            'inRecycleBin' => false,
            'usageStatus' => UsageStatus::UNUSED,
            'detectorsComplete' => true,
            'stale' => false,
            'dateScanned' => $now->modify('-1 hour'),
            'maxScanAgeHours' => 24,
            'changedSinceScan' => false,
            'currentUses' => [],
            'protection' => null,
            'dateCreated' => $now->modify('-60 days'),
            'minAgeDays' => 30,
            'fileAccessible' => true,
            'backupProblem' => null,
            'sourcesChanged' => false,
            'locked' => false,
            'now' => $now,
        ];
    }

    public function testAnUnusedOldUnprotectedAssetIsEligible(): void
    {
        self::assertSame([], Eligibility::blockers(self::eligibleFacts()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function blockers(): iterable
    {
        $now = new DateTimeImmutable('2026-06-01 12:00:00');
        yield 'used' => [['usageStatus' => UsageStatus::USED], Eligibility::NOT_UNUSED];
        yield 'uncertain' => [['usageStatus' => UsageStatus::UNCERTAIN], Eligibility::NOT_UNUSED];
        yield 'draft only' => [['usageStatus' => UsageStatus::DRAFT_ONLY], Eligibility::NOT_UNUSED];
        yield 'revision only' => [['usageStatus' => UsageStatus::REVISION_ONLY], Eligibility::NOT_UNUSED];
        yield 'not scanned' => [['usageStatus' => UsageStatus::NOT_SCANNED], Eligibility::NOT_SCANNED];
        yield 'never scanned' => [['dateScanned' => null], Eligibility::NOT_SCANNED];
        yield 'incomplete detectors' => [['detectorsComplete' => false], Eligibility::DETECTORS_INCOMPLETE];
        yield 'stale' => [['stale' => true], Eligibility::STALE];
        yield 'scan too old' => [['dateScanned' => $now->modify('-25 hours')], Eligibility::SCAN_TOO_OLD];
        yield 'changed after scan' => [['changedSinceScan' => true], Eligibility::CHANGED];
        yield 'used now' => [['currentUses' => ['Relation fields: 1']], Eligibility::USED_NOW];
        yield 'protected' => [['protection' => 'Volume: Brand'], Eligibility::PROTECTED];
        yield 'too recent' => [['dateCreated' => $now->modify('-2 days')], Eligibility::TOO_RECENT];
        yield 'file unreachable' => [['fileAccessible' => false], Eligibility::FILE_INACCESSIBLE];
        yield 'no backup' => [['backupProblem' => 'Disk full'], Eligibility::BACKUP_UNAVAILABLE];
        yield 'no permission' => [['canDelete' => false], Eligibility::NO_PERMISSION];
        yield 'cleanup off' => [['cleanupEnabled' => false], Eligibility::CLEANUP_DISABLED];
        yield 'already in the bin' => [['inRecycleBin' => true], Eligibility::IN_RECYCLE_BIN];
        yield 'locked' => [['locked' => true], Eligibility::LOCKED];
        yield 'templates changed' => [['sourcesChanged' => true], Eligibility::SOURCES_CHANGED];
        yield 'gone' => [['exists' => false], Eligibility::NOT_FOUND];
    }

    #[DataProvider('blockers')]
    public function testEveryRuleBlocksOnItsOwn(array $override, string $code): void
    {
        self::assertArrayHasKey($code, Eligibility::blockers(self::eligibleFacts($override)));
    }

    public function testScanFreshness(): void
    {
        $now = new DateTimeImmutable('2026-06-01 12:00:00');

        self::assertTrue(ScanFreshness::isFresh($now->modify('-23 hours'), 24, $now));
        self::assertFalse(ScanFreshness::isFresh($now->modify('-25 hours'), 24, $now));
        self::assertFalse(ScanFreshness::isFresh(null, 24, $now));
        // A scan dated in the future (clock skew) is not trusted.
        self::assertFalse(ScanFreshness::isFresh($now->modify('+1 hour'), 24, $now));

        $then = $now->modify('-1 hour');
        self::assertFalse(ScanFreshness::changed(10, $then, $then, 10, $then, $then));
        self::assertTrue(ScanFreshness::changed(10, $then, $then, 10, $now, $then), 'File replaced');
        self::assertTrue(ScanFreshness::changed(10, $then, $then, 10, $then, $now), 'Saved after the scan');
        self::assertTrue(ScanFreshness::changed(10, $then, null, 10, $then, $then), 'No snapshot');
    }

    public function testRetention(): void
    {
        $deleted = new DateTimeImmutable('2026-06-01 00:00:00');

        self::assertSame('2026-07-01', Retention::expiresAt($deleted, 30)->format('Y-m-d'));
        self::assertTrue(Retention::isExpired(Retention::expiresAt($deleted, 30), new DateTimeImmutable('2026-07-02')));
        self::assertFalse(Retention::isExpired(Retention::expiresAt($deleted, 30), new DateTimeImmutable('2026-06-15')));
        self::assertNull(Retention::exactRestoreUntil($deleted, 0));
        self::assertSame('2026-07-01', Retention::exactRestoreUntil($deleted, 30 * 86400)?->format('Y-m-d'));
        self::assertTrue(Retention::olderThan($deleted, 30, new DateTimeImmutable('2026-07-01')));
        self::assertFalse(Retention::olderThan($deleted, 30, new DateTimeImmutable('2026-06-30')));
    }
}
