<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * Reads asset queries written in templates and PHP, such as
 * `craft.assets().filename('company-logo.svg').one()` or `Asset::find()->id(12)->one()`, without
 * running them.
 *
 * A query whose arguments are all literals names its assets (by file name, ID or UID). A query that
 * also relies on values only known when a page renders (a variable, a function call) can return
 * assets nobody can name in advance: it is reported as dynamic, with the volumes it is limited to
 * when those are literal, so those assets can be treated as uncertain. Queries narrowed by
 * `relatedTo()` follow Craft's relations, which the relations detector already reads.
 */
final class AssetQueryParser
{
    /** Methods that name specific assets. */
    private const IDENTIFYING = ['id', 'uid', 'filename'];

    /** Methods that narrow by location. */
    private const LOCATING = ['volume', 'volumeid', 'folderid', 'folderpath', 'kind', 'extension', 'includesubfolders', 'filesize', 'size', 'width', 'height', 'datemodified', 'search', 'title'];

    /** Methods that make the result depend on relations. */
    private const RELATIONAL = ['relatedto', 'andrelatedto', 'relatedvia', 'notrelatedto'];

    /**
     * @return list<array{line: int, expression: string, filenames: list<string>, ids: list<int>, uids: list<string>, volumes: list<string>, patterns: list<string>, dynamic: bool, relational: bool}>
     */
    public static function parse(string $source): array
    {
        $queries = [];

        if (!preg_match_all('/craft\.assets\b(\s*\()?|\\\\?(?:craft\\\\elements\\\\)?Asset::find\s*\(/', $source, $starts, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        foreach ($starts[0] as [$match, $offset]) {
            $position = $offset + strlen($match);
            $calls = [];
            $isPhp = str_contains($match, '::');

            // craft.assets({filename: 'x'}) and Asset::find() take criteria as their own argument.
            if (str_ends_with(rtrim($match), '(')) {
                $args = self::balanced($source, $position - 1);

                if ($args === null) {
                    continue;
                }

                $position += strlen($args) - 1;
                $inner = trim(substr($args, 1, -1));

                if ($inner !== '') {
                    $calls[] = ['criteria', $inner];
                }
            }

            // The chain: .method(args), ->method(args) or .property, across whitespace and new lines.
            while (preg_match('/\G\s*(?:\.|->)\s*([a-zA-Z_][a-zA-Z0-9_]*)/', $source, $call, 0, $position)) {
                $position += strlen($call[0]);
                $args = null;

                if (preg_match('/\G\s*\(/', $source, $open, 0, $position)) {
                    $position += strlen($open[0]) - 1;
                    $args = self::balanced($source, $position);

                    if ($args === null) {
                        break;
                    }

                    $position += strlen($args);
                    $args = trim(substr($args, 1, -1));
                }

                $calls[] = [$call[1], $args];
            }

            $queries[] = self::analyse($calls, ReferenceExtractor::lineAt($source, $offset), $isPhp ? 'Asset::find()' : 'craft.assets()');
        }

        return $queries;
    }

    /**
     * @param list<array{0: string, 1: string|null}> $calls
     * @return array{line: int, expression: string, filenames: list<string>, ids: list<int>, uids: list<string>, volumes: list<string>, patterns: list<string>, dynamic: bool, relational: bool}
     */
    private static function analyse(array $calls, int $line, string $root): array
    {
        $result = ['line' => $line, 'expression' => $root, 'filenames' => [], 'ids' => [], 'uids' => [], 'volumes' => [], 'patterns' => [], 'dynamic' => false, 'relational' => false];
        $names = [];
        $identified = false;
        $unknown = false;

        foreach ($calls as [$method, $args]) {
            if ($method === 'criteria') {
                foreach (self::criteria((string)$args) as $key => $value) {
                    self::apply($result, strtolower($key), $value, $identified, $unknown);
                }

                continue;
            }

            $names[] = $method;
            $lower = strtolower($method);

            if (in_array($lower, self::IDENTIFYING, true) || in_array($lower, self::LOCATING, true) || in_array($lower, self::RELATIONAL, true)) {
                self::apply($result, $lower, $args === null ? null : self::literal($args), $identified, $unknown);
            }
        }

        $result['expression'] = $root . implode('', array_map(static fn(string $name): string => ".$name()", array_slice(array_values(array_unique($names)), 0, 6)));
        $result['dynamic'] = !$result['relational'] && (!$identified || $unknown);

        return $result;
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function apply(array &$result, string $method, mixed $value, bool &$identified, bool &$unknown): void
    {
        if (in_array($method, self::RELATIONAL, true)) {
            $result['relational'] = true;

            return;
        }

        if ($value === false) {
            // Not a literal: known only when the page renders.
            if (in_array($method, self::IDENTIFYING, true) || $method === 'volume' || $method === 'volumeid') {
                $unknown = true;
            }

            return;
        }

        $values = is_array($value) ? $value : [$value];

        switch ($method) {
            case 'id':
                foreach ($values as $id) {
                    if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                        $result['ids'][] = (int)$id;
                        $identified = true;
                    } else {
                        $unknown = true;
                    }
                }
                break;
            case 'uid':
                foreach ($values as $uid) {
                    if (is_string($uid) && preg_match('/^[0-9a-f-]{36}$/i', $uid)) {
                        $result['uids'][] = strtolower($uid);
                        $identified = true;
                    }
                }
                break;
            case 'filename':
                foreach ($values as $name) {
                    if (!is_string($name) || $name === '') {
                        continue;
                    }

                    if (strpbrk($name, '*?') !== false || str_starts_with($name, 'not ')) {
                        $result['patterns'][] = $name;
                    } else {
                        $result['filenames'][] = $name;
                    }

                    $identified = true;
                }
                break;
            case 'volume':
                foreach ($values as $handle) {
                    if (is_string($handle) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $handle)) {
                        $result['volumes'][] = $handle;
                    }
                }
                break;
        }
    }

    /**
     * A literal value: a quoted string, an integer, or a list of them. False when anything else
     * (a variable, an expression, a function call) is in it.
     */
    private static function literal(string $args): mixed
    {
        $args = trim($args);

        if ($args === '') {
            return null;
        }

        if (preg_match('/^(?:"([^"\\\\]*)"|\'([^\'\\\\]*)\')$/', $args, $match)) {
            $value = $match[2] ?? $match[1];

            // Twig interpolation inside a double-quoted string is a runtime value.
            return str_contains($value, '#{') ? false : $value;
        }

        if (preg_match('/^-?\d+$/', $args)) {
            return (int)$args;
        }

        if (preg_match('/^\[(.*)\]$/s', $args, $match)) {
            $items = [];

            foreach (self::splitTopLevel($match[1]) as $item) {
                $value = self::literal($item);

                if ($value === false || is_array($value)) {
                    return false;
                }

                if ($value !== null) {
                    $items[] = $value;
                }
            }

            return $items;
        }

        return false;
    }

    /**
     * Criteria passed as an object or array: `{filename: 'x', volume: 'y'}` or `['filename' => 'x']`.
     *
     * @return array<string, mixed>
     */
    private static function criteria(string $args): array
    {
        if (!preg_match('/^[\{\[](.*)[\}\]]$/s', trim($args), $match)) {
            // A variable holding criteria: nothing can be known.
            return ['id' => false];
        }

        $criteria = [];

        foreach (self::splitTopLevel($match[1]) as $pair) {
            if (preg_match('/^\s*["\']?([a-zA-Z_][a-zA-Z0-9_]*)["\']?\s*(?::|=>)\s*(.+)$/s', $pair, $kv)) {
                $criteria[$kv[1]] = self::literal($kv[2]);
            }
        }

        return $criteria;
    }

    /**
     * Splits on commas that are not inside brackets or quotes.
     *
     * @return list<string>
     */
    private static function splitTopLevel(string $text): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($quote !== null) {
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $char . $text[++$i];
                    continue;
                }

                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif (str_contains('([{', $char)) {
                $depth++;
            } elseif (str_contains(')]}', $char)) {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }

            $current .= $char;
        }

        if (trim($current) !== '') {
            $parts[] = trim($current);
        }

        return $parts;
    }

    /**
     * The bracketed text starting at an opening parenthesis, quotes respected; null if unbalanced.
     */
    private static function balanced(string $source, int $start): ?string
    {
        $depth = 0;
        $quote = null;
        $length = min(strlen($source), $start + 4000);

        for ($i = $start; $i < $length; $i++) {
            $char = $source[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }
}
