<?php

namespace Tahadudhiya\AssetMonitor\helpers;

use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\Reason;
use Tahadudhiya\AssetMonitor\enums\SourceState;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\enums\UsageStatus;

/**
 * The only place an asset's usage status is decided. Pure: it is given what the detectors found
 * and how the scan went, and returns the status with its reason.
 *
 * The rules, in order:
 *
 * 1. Any reference from current content (live, disabled or unpublished), a template, the website
 *    or another detector, at high or medium confidence: **used**.
 * 2. Otherwise, if the file couldn't be checked, a required detector didn't complete or is turned
 *    off: **uncertain**. A failure is never read as "nothing found".
 * 3. Otherwise, references only from drafts: **draft only**; only from revisions: **revision only**;
 *    only from trashed content: **uncertain** (it can be restored).
 * 4. Otherwise, a low-confidence hit (a matching file name, a wildcard query) or a dynamic
 *    template query that could return it: **uncertain**.
 * 5. Only then: **potentially unused**. Never "unused": nothing can rule out use outside Craft.
 */
final class Classifier
{
    /**
     * @param list<array{sourceType: string, sourceState: string, confidence: string, method?: string}> $evidence
     * @param list<string> $incompleteDetectors Labels of required detectors that failed or did not run.
     * @param list<string> $disabledDetectors Labels of required detectors turned off in the settings.
     * @param string|null $dynamicReference Where a template queries the asset's volume dynamically.
     * @return array{status: UsageStatus, reason: Reason, params: array<string, scalar>, usageCount: int, liveUsageCount: int}
     */
    public static function classify(
        bool $scanned,
        array $evidence,
        FileStatus $fileStatus,
        array $incompleteDetectors = [],
        array $disabledDetectors = [],
        ?string $dynamicReference = null,
    ): array {
        $live = 0;
        $drafts = 0;
        $revisions = 0;
        $trashed = 0;
        $low = [];
        $sources = [];

        foreach ($evidence as $item) {
            $confidence = Confidence::tryFrom($item['confidence']) ?? Confidence::LOW;
            $state = SourceState::tryFrom($item['sourceState']) ?? SourceState::LIVE;

            if ($confidence === Confidence::LOW) {
                $low[$item['method'] ?? $item['sourceType']] = true;
                continue;
            }

            match ($state) {
                SourceState::LIVE => $live++,
                SourceState::DRAFT => $drafts++,
                SourceState::REVISION => $revisions++,
                SourceState::TRASHED => $trashed++,
            };

            if ($state === SourceState::LIVE) {
                $sources[$item['sourceType']] = (SourceType::tryFrom($item['sourceType']) ?? SourceType::CUSTOM)->label();
            }
        }

        $result = static fn(UsageStatus $status, Reason $reason, array $params = []): array => [
            'status' => $status,
            'reason' => $reason,
            'params' => $params,
            'usageCount' => count($evidence),
            'liveUsageCount' => $live,
        ];

        if (!$scanned) {
            return $result(UsageStatus::NOT_SCANNED, Reason::NOT_SCANNED);
        }

        if ($live > 0) {
            return $result(UsageStatus::USED, Reason::USED, ['count' => $live, 'sources' => implode(', ', $sources)]);
        }

        if ($fileStatus->isInconclusive()) {
            return $result(UsageStatus::UNCERTAIN, Reason::FILE_INACCESSIBLE, ['status' => $fileStatus->label()]);
        }

        if ($incompleteDetectors !== []) {
            return $result(UsageStatus::UNCERTAIN, Reason::DETECTOR_INCOMPLETE, ['detectors' => implode(', ', $incompleteDetectors)]);
        }

        if ($disabledDetectors !== []) {
            return $result(UsageStatus::UNCERTAIN, Reason::DETECTOR_DISABLED, ['detectors' => implode(', ', $disabledDetectors)]);
        }

        if ($drafts > 0) {
            return $result(UsageStatus::DRAFT_ONLY, Reason::DRAFT_ONLY, ['count' => $drafts]);
        }

        if ($revisions > 0) {
            return $result(UsageStatus::REVISION_ONLY, Reason::REVISION_ONLY, ['count' => $revisions]);
        }

        if ($trashed > 0) {
            return $result(UsageStatus::UNCERTAIN, Reason::TRASHED_ONLY);
        }

        if ($low !== []) {
            return $result(UsageStatus::UNCERTAIN, Reason::LOW_CONFIDENCE, ['methods' => implode(', ', array_keys($low))]);
        }

        if ($dynamicReference !== null) {
            return $result(UsageStatus::UNCERTAIN, Reason::DYNAMIC_REFERENCE, ['location' => $dynamicReference]);
        }

        return $result(UsageStatus::UNUSED, Reason::NO_USAGE);
    }
}
