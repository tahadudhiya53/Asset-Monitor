<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * What the control panel's charts need to draw: SVG polyline points for a series, and bar widths.
 * Charts always come with a table of the same numbers for screen readers.
 */
final class Charts
{
    /**
     * Points for an SVG polyline in a box of the given size, scaled to the series' maximum.
     *
     * @param list<int|float> $values
     */
    public static function linePoints(array $values, int $width = 600, int $height = 160, int $padding = 8): string
    {
        $count = count($values);

        if ($count === 0) {
            return '';
        }

        $max = max($values) ?: 1;
        $min = min(0, min($values));
        $range = ($max - $min) ?: 1;
        $points = [];

        foreach ($values as $i => $value) {
            $x = $count === 1 ? $width / 2 : $padding + ($width - 2 * $padding) * $i / ($count - 1);
            $y = $height - $padding - ($height - 2 * $padding) * (($value - $min) / $range);
            $points[] = round($x, 1) . ',' . round($y, 1);
        }

        return implode(' ', $points);
    }

    /**
     * Each value's share of the largest, as a CSS width percentage (at least 1 for non-zero values).
     *
     * @param array<array-key, int|float> $values
     * @return array<array-key, float>
     */
    public static function barWidths(array $values): array
    {
        $max = $values === [] ? 0 : max($values);

        return array_map(static fn(int|float $value): float => $max > 0 ? ($value > 0 ? max(1.0, round($value / $max * 100, 1)) : 0.0) : 0.0, $values);
    }
}
