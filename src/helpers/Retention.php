<?php

namespace Tahadudhiya\AssetMonitor\helpers;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/** Dates of the recycle bin and of age limits. Pure. */
final class Retention
{
    /** When an item moved to the recycle bin at $deletedAt may be permanently deleted. */
    public static function expiresAt(DateTimeInterface $deletedAt, int $days): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($deletedAt)->add(new DateInterval('P' . max(1, $days) . 'D'));
    }

    public static function isExpired(?DateTimeInterface $expiresAt, DateTimeInterface $now): bool
    {
        return $expiresAt !== null && $expiresAt->getTimestamp() <= $now->getTimestamp();
    }

    /**
     * Until when Craft keeps the trashed asset, so it can be restored with its ID, UID and
     * relations. Null when Craft never deletes trashed elements (`softDeleteDuration` 0).
     */
    public static function exactRestoreUntil(DateTimeInterface $deletedAt, int $softDeleteSeconds): ?DateTimeImmutable
    {
        if ($softDeleteSeconds <= 0) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($deletedAt)->add(new DateInterval('PT' . $softDeleteSeconds . 'S'));
    }

    /** Whether something created at $date is at least $days days old. */
    public static function olderThan(DateTimeInterface $date, int $days, DateTimeInterface $now): bool
    {
        return $now->getTimestamp() - $date->getTimestamp() >= $days * 86400;
    }

    public static function ageInDays(DateTimeInterface $date, DateTimeInterface $now): int
    {
        return max(0, intdiv($now->getTimestamp() - $date->getTimestamp(), 86400));
    }
}
