<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/** Choosing which copy of a duplicate group to keep, and what removing the others would save. Pure. */
final class Duplicates
{
    /**
     * The member to keep: protected before unprotected, then the most used, then the oldest, then
     * the lowest ID. Never chosen by file name, which says nothing about which copy matters.
     *
     * @param list<array{assetId: int, usageCount: int, isProtected: bool, dateCreated: string|null}> $members
     */
    public static function primary(array $members): ?int
    {
        if ($members === []) {
            return null;
        }

        usort($members, static fn(array $a, array $b): int => [(int)$b['isProtected'], $b['usageCount'], (string)$a['dateCreated'], $a['assetId']]
            <=> [(int)$a['isProtected'], $a['usageCount'], (string)$b['dateCreated'], $b['assetId']]);

        return $members[0]['assetId'];
    }

    /** Bytes freed by keeping one copy of $count identical files of $size bytes. */
    public static function savings(int $count, int $size): int
    {
        return $count > 1 ? ($count - 1) * max(0, $size) : 0;
    }

    /**
     * Groups of identical content: hash => asset IDs, only hashes shared by two or more.
     *
     * @param array<int, string|null> $hashes Asset ID => SHA-256 (null when unknown).
     * @return array<string, list<int>>
     */
    public static function group(array $hashes): array
    {
        $groups = [];

        foreach ($hashes as $assetId => $hash) {
            if ($hash !== null && preg_match('/^[0-9a-f]{64}$/', $hash)) {
                $groups[$hash][] = (int)$assetId;
            }
        }

        return array_filter($groups, static fn(array $ids): bool => count($ids) > 1);
    }

    /**
     * Whether a stored hash still describes the file: same size and same file date.
     */
    public static function hashValid(?string $hash, ?int $hashSize, ?int $hashDate, ?int $size, ?int $fileDate): bool
    {
        return $hash !== null && $hashSize !== null && $hashSize === $size && $hashDate === $fileDate;
    }
}
