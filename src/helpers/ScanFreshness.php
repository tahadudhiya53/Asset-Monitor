<?php

namespace Tahadudhiya\AssetMonitor\helpers;

use DateTimeInterface;

/** Whether a scan result is recent enough, and whether the asset changed after it. Pure. */
final class ScanFreshness
{
    public static function isFresh(?DateTimeInterface $scannedAt, int $maxAgeHours, DateTimeInterface $now): bool
    {
        if ($scannedAt === null || $maxAgeHours < 1) {
            return false;
        }

        $age = $now->getTimestamp() - $scannedAt->getTimestamp();

        return $age >= -300 && $age <= $maxAgeHours * 3600;
    }

    /**
     * Whether the asset is not what it was when scanned: another size, file date, or a later save.
     * A missing snapshot counts as changed.
     */
    public static function changed(
        ?int $scannedSize,
        ?DateTimeInterface $scannedFileDate,
        ?DateTimeInterface $scannedUpdated,
        ?int $currentSize,
        ?DateTimeInterface $currentFileDate,
        ?DateTimeInterface $currentUpdated,
    ): bool {
        if ($scannedUpdated === null) {
            return true;
        }

        if ($scannedSize !== $currentSize) {
            return true;
        }

        if (($scannedFileDate?->getTimestamp()) !== ($currentFileDate?->getTimestamp())) {
            return true;
        }

        return $currentUpdated !== null && $currentUpdated->getTimestamp() > $scannedUpdated->getTimestamp();
    }
}
