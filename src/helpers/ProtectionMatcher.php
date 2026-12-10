<?php

namespace Tahadudhiya\AssetMonitor\helpers;

use DateTimeInterface;
use Tahadudhiya\AssetMonitor\enums\ProtectionType;

/**
 * Whether a protection rule applies to an asset. Pure.
 *
 * Patterns are case-insensitive globs: `*` matches anything but a slash, `**` anything including
 * slashes, `?` one character. File name patterns match the file name; path patterns match
 * `volumeHandle/folder/path/filename`. Folder rules cover their subfolders.
 */
final class ProtectionMatcher
{
    /**
     * @param array{type: string, assetId?: int|null, volumeId?: int|null, pattern?: string|null, enabled?: bool, expiresAt?: DateTimeInterface|null} $rule
     * @param array{id: int, volumeId: int, volumeHandle: string, folderPath: string, filename: string} $asset
     */
    public static function matches(array $rule, array $asset, DateTimeInterface $now): bool
    {
        if (!($rule['enabled'] ?? true)) {
            return false;
        }

        if (isset($rule['expiresAt']) && $rule['expiresAt']->getTimestamp() <= $now->getTimestamp()) {
            return false;
        }

        $pattern = (string)($rule['pattern'] ?? '');

        return match (ProtectionType::tryFrom($rule['type'])) {
            ProtectionType::ASSET => (int)($rule['assetId'] ?? 0) === $asset['id'],
            ProtectionType::VOLUME => (int)($rule['volumeId'] ?? 0) === $asset['volumeId'],
            ProtectionType::FOLDER => (int)($rule['volumeId'] ?? 0) === $asset['volumeId'] && str_starts_with(strtolower($asset['folderPath']), strtolower(rtrim($pattern, '/') === '' ? '' : rtrim($pattern, '/') . '/')),
            ProtectionType::FILENAME => self::glob($pattern, $asset['filename']),
            ProtectionType::PATH => self::glob(ltrim($pattern, '/'), $asset['volumeHandle'] . '/' . $asset['folderPath'] . $asset['filename']),
            ProtectionType::EXTENSION => in_array(strtolower(pathinfo($asset['filename'], PATHINFO_EXTENSION)), array_map(static fn(string $ext): string => strtolower(ltrim(trim($ext), '.')), explode(',', $pattern)), true),
            null => false,
        };
    }

    public static function glob(string $pattern, string $subject): bool
    {
        if ($pattern === '') {
            return false;
        }

        $regex = '';
        $length = strlen($pattern);

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '*' && ($pattern[$i + 1] ?? '') === '*') {
                $regex .= '.*';
                $i++;
            } elseif ($char === '*') {
                $regex .= '[^/]*';
            } elseif ($char === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($char, '#');
            }
        }

        return (bool)preg_match('#^' . $regex . '$#iu', $subject);
    }

    /** Whether a typed pattern is acceptable for its rule type. */
    public static function validPattern(ProtectionType $type, string $pattern): bool
    {
        $pattern = trim($pattern);

        if ($pattern === '' || strlen($pattern) > 255 || preg_match('/[\x00-\x1f]/', $pattern)) {
            return false;
        }

        return match ($type) {
            ProtectionType::EXTENSION => (bool)preg_match('/^\.?[a-z0-9]{1,16}(\s*,\s*\.?[a-z0-9]{1,16})*$/i', $pattern),
            ProtectionType::FILENAME => !str_contains($pattern, '/'),
            default => true,
        };
    }
}
