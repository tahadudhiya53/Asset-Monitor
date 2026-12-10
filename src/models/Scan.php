<?php

namespace Tahadudhiya\AssetMonitor\models;

use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use DateTime;
use Tahadudhiya\AssetMonitor\enums\DetectorStatus;
use Tahadudhiya\AssetMonitor\enums\ScanPhase;
use Tahadudhiya\AssetMonitor\enums\ScanStatus;
use Tahadudhiya\AssetMonitor\enums\ScanType;

/** One scan run, as read from `assetmonitor_scans`. */
final class Scan
{
    /**
     * @param array{volumeIds?: list<int>|null, assetIds?: list<int>|null} $scope
     * @param array<string, string> $detectors
     * @param array<string, string> $dynamicReferences
     * @param list<string> $warnings
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $summary
     */
    public function __construct(
        public readonly int $id,
        public readonly ScanType $type,
        public readonly ScanStatus $status,
        public readonly ?ScanPhase $phase,
        public readonly array $scope,
        public readonly ?int $userId,
        public readonly int $totalItems,
        public readonly int $processedItems,
        public readonly array $detectors,
        public readonly array $dynamicReferences,
        public readonly ?string $sourceFingerprint,
        public readonly array $warnings,
        public readonly int $warningCount,
        public readonly int $errorCount,
        public readonly ?string $error,
        public readonly int $attempts,
        public readonly array $cursor,
        public readonly array $summary,
        public readonly ?DateTime $startedAt,
        public readonly ?DateTime $completedAt,
        public readonly ?int $durationSeconds,
        public readonly DateTime $dateCreated,
        public readonly DateTime $dateUpdated,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $date = static fn(?string $value): ?DateTime => $value ? (DateTimeHelper::toDateTime($value) ?: null) : null;
        $json = static fn(?string $value): array => $value ? (array)(Json::decodeIfJson($value) ?: []) : [];

        return new self(
            id: (int)$row['id'],
            type: ScanType::from((string)$row['type']),
            status: ScanStatus::from((string)$row['status']),
            phase: $row['phase'] !== null ? ScanPhase::tryFrom((string)$row['phase']) : null,
            scope: $json($row['scope']),
            userId: $row['userId'] !== null ? (int)$row['userId'] : null,
            totalItems: (int)$row['totalItems'],
            processedItems: (int)$row['processedItems'],
            detectors: $json($row['detectors']),
            dynamicReferences: $json($row['dynamicReferences']),
            sourceFingerprint: $row['sourceFingerprint'],
            warnings: array_values(array_map('strval', $json($row['warnings']))),
            warningCount: (int)$row['warningCount'],
            errorCount: (int)$row['errorCount'],
            error: $row['error'],
            attempts: (int)$row['attempts'],
            cursor: $json($row['cursor']),
            summary: $json($row['summary']),
            startedAt: $date($row['startedAt']),
            completedAt: $date($row['completedAt']),
            durationSeconds: $row['durationSeconds'] !== null ? (int)$row['durationSeconds'] : null,
            dateCreated: $date($row['dateCreated']) ?? new DateTime(),
            dateUpdated: $date($row['dateUpdated']) ?? new DateTime(),
        );
    }

    /** Progress of the current phase, 0–1. */
    public function phaseProgress(): float
    {
        $total = (int)($this->cursor['phaseTotal'] ?? 0);
        $done = (int)($this->cursor['phaseDone'] ?? 0);

        return $total > 0 ? min(1.0, $done / $total) : 0.0;
    }

    /** Share of the assets in scope the inventory has read, 0–1. */
    public function progress(): float
    {
        return $this->totalItems > 0 ? min(1.0, $this->processedItems / $this->totalItems) : ($this->status === ScanStatus::COMPLETED ? 1.0 : 0.0);
    }

    /** @return array<string, DetectorStatus> */
    public function detectorStatuses(): array
    {
        return array_map(static fn(string $status): DetectorStatus => DetectorStatus::tryFrom($status) ?? DetectorStatus::PENDING, $this->detectors);
    }

    /** Whether every detector the scan ran completed. */
    public function detectorsComplete(): bool
    {
        foreach ($this->detectorStatuses() as $status) {
            if ($status !== DetectorStatus::COMPLETED) {
                return false;
            }
        }

        return $this->detectors !== [];
    }

    /** Whether the scan covered everything, not some volumes or assets. */
    public function isWholeLibrary(): bool
    {
        return $this->type === ScanType::FULL && empty($this->scope['volumeIds']) && empty($this->scope['assetIds']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'typeLabel' => $this->type->label(),
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'phase' => $this->phase?->value,
            'phaseLabel' => $this->phase?->label(),
            'phaseProgress' => round($this->phaseProgress(), 3),
            'progress' => round($this->progress(), 3),
            'totalItems' => $this->totalItems,
            'processedItems' => $this->processedItems,
            'warningCount' => $this->warningCount,
            'errorCount' => $this->errorCount,
            'error' => $this->error,
            'attempts' => $this->attempts,
            'startedAt' => $this->startedAt?->format(DATE_ATOM),
            'completedAt' => $this->completedAt?->format(DATE_ATOM),
            'durationSeconds' => $this->durationSeconds,
        ];
    }
}
