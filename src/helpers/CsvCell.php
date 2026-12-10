<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * Makes a value safe for a CSV cell that a spreadsheet will open: a value starting like a formula
 * (`=`, `+`, `-`, `@`, tab, carriage return, or full-width equivalents) gets a leading apostrophe,
 * so it is shown as text and never evaluated.
 */
final class CsvCell
{
    public static function escape(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }

        $text = is_scalar($value) || $value instanceof \Stringable ? (string)$value : (string)json_encode($value);
        // Control characters other than tab and new lines have no place in a cell.
        $text = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        if ($text !== '' && preg_match('/^[\s]*[=+\-@\t\r\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $text)) {
            return "'" . $text;
        }

        return $text;
    }

    /**
     * @param list<mixed> $row
     * @return list<string>
     */
    public static function row(array $row): array
    {
        return array_map([self::class, 'escape'], $row);
    }
}
