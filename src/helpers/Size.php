<?php

namespace Tahadudhiya\AssetMonitor\helpers;

use Craft;

/** File sizes as people read them, and the size group of an asset kind. */
final class Size
{
    private const DOCUMENT_KINDS = ['pdf', 'word', 'excel', 'powerpoint', 'text', 'json', 'xml', 'html', 'javascript', 'php', 'access', 'illustrator', 'photoshop'];

    public static function format(int|float|null $bytes, int $precision = 1): string
    {
        if ($bytes === null) {
            return '—';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $bytes = max(0, (float)$bytes);
        $power = $bytes > 0 ? min((int)floor(log($bytes, 1024)), count($units) - 1) : 0;
        $value = $bytes / (1024 ** $power);

        return ($power === 0 ? (string)(int)$value : number_format($value, $precision)) . ' ' . $units[$power];
    }

    /** The oversized-threshold group of a Craft asset kind. */
    public static function group(string $kind): string
    {
        return match (true) {
            $kind === 'image' => 'image',
            $kind === 'video' => 'video',
            $kind === 'audio' => 'audio',
            $kind === 'compressed' => 'archive',
            in_array($kind, self::DOCUMENT_KINDS, true) => 'document',
            default => 'other',
        };
    }

    public static function groupLabel(string $group): string
    {
        return match ($group) {
            'image' => Craft::t('asset-monitor', 'Images'),
            'document' => Craft::t('asset-monitor', 'Documents'),
            'video' => Craft::t('asset-monitor', 'Videos'),
            'audio' => Craft::t('asset-monitor', 'Audio'),
            'archive' => Craft::t('asset-monitor', 'Archives'),
            default => Craft::t('asset-monitor', 'Other files'),
        };
    }

    /** A share of a total, as a percentage with one decimal, or 0 when there is no total. */
    public static function percent(int|float $part, int|float $total): float
    {
        return $total > 0 ? round($part / $total * 100, 1) : 0.0;
    }
}
