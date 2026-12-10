<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * Finds what might reference an asset in a piece of text: Craft reference tags, URLs in HTML
 * attributes (`src`, `href`, `srcset`, `poster`, `data-src`…), CSS `url()` values, and quoted
 * paths ending in a file extension (JavaScript, JSON, Markdown). Pure and side-effect free: it
 * never runs the code it reads.
 *
 * Each hit carries the line it is on, so evidence can point at the place without storing the text.
 */
final class ReferenceExtractor
{
    /** The asset ID in a reference tag: `{asset:123}`, `{asset:123:url}`, `{asset:123@1:url||…}`. */
    public const REFERENCE_TAG = '/\{asset:(\d+)(?=[:@}|])/';

    private const URL_ATTRIBUTES = ['src', 'href', 'poster', 'data-src', 'data-href', 'data-bg', 'data-background', 'data-image', 'data-poster', 'content', 'xlink:href', 'action', 'data', 'background'];

    private const SRCSET_ATTRIBUTES = ['srcset', 'data-srcset', 'imagesrcset'];

    /**
     * @return list<array{assetId: int, line: int}>
     */
    public static function referenceTags(string $text): array
    {
        $found = [];

        // Editors and purifiers can store a tag URL-encoded inside src/href: %7Basset%3A12%3Aurl%7D.
        $text = self::decodeReferenceTags($text);

        if (!str_contains($text, '{asset:')) {
            return $found;
        }

        preg_match_all(self::REFERENCE_TAG, $text, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[1] as [$id, $offset]) {
            $found[] = ['assetId' => (int)$id, 'line' => self::lineAt($text, $offset)];
        }

        return $found;
    }

    /**
     * Decodes URL-encoded reference tags (`%7Basset%3A12%3Aurl%7D` → `{asset:12:url}`) so they are
     * found like any other. Only the characters of a tag are decoded, so line numbers don't move.
     */
    public static function decodeReferenceTags(string $text): string
    {
        if (stripos($text, '%7Basset') === false) {
            return $text;
        }

        return (string)preg_replace_callback('/%7Basset(?:%3A|:)[^"\'\s<>]*/i', static fn(array $m): string => str_ireplace(['%7B', '%7D', '%3A', '%7C', '%40', '%2F'], ['{', '}', ':', '|', '@', '/'], $m[0]), $text);
    }

    /**
     * URLs and paths that may name a file, with the method that found each.
     *
     * @param list<string> $extensions File extensions a quoted path must end with to count.
     * @return list<array{url: string, method: string, line: int}>
     */
    public static function urls(string $text, array $extensions = []): array
    {
        $found = [];
        $seen = [];
        $add = static function(string $url, string $method, int $offset) use (&$found, &$seen, $text): void {
            $url = trim($url);

            if ($url === '' || strlen($url) > 2048 || str_starts_with($url, '#')) {
                return;
            }

            $key = $method . '|' . $url . '|' . $offset;

            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $found[] = ['url' => $url, 'method' => $method, 'line' => self::lineAt($text, $offset)];
            }
        };

        // HTML attributes (quoted or bare), including escaped quotes inside JSON strings.
        $attributes = implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), [...self::URL_ATTRIBUTES, ...self::SRCSET_ATTRIBUTES]));

        if (preg_match_all('/(?<![\w-])(' . $attributes . ')\s*=\s*(?:\\\\?"((?:[^"\\\\]|\\\\(?!"))*)\\\\?"|\'([^\']*)\'|([^\s>"\']+))/i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $name = strtolower($match[1][0]);
                [$value, $offset] = self::firstGroup($match, [2, 3, 4]);

                if (in_array($name, self::SRCSET_ATTRIBUTES, true)) {
                    foreach (self::srcset($value) as $url) {
                        $add($url, 'srcset', $offset);
                    }
                } else {
                    $add($value, 'html-attribute', $offset);
                }
            }
        }

        // CSS url(), in stylesheets and inline styles.
        if (preg_match_all('/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s]*))\s*\)/i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                [$value, $offset] = self::firstGroup($match, [1, 2, 3]);
                $add($value, 'css-url', $offset);
            }
        }

        // CSS @import "file.css".
        if (preg_match_all('/@import\s+(?:"([^"]+)"|\'([^\']+)\')/i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                [$value, $offset] = self::firstGroup($match, [1, 2]);
                $add($value, 'css-url', $offset);
            }
        }

        // Quoted paths and absolute URLs that end in a known extension (JS, JSON, Markdown, Twig strings).
        if ($extensions !== []) {
            $ext = implode('|', array_map(static fn(string $e): string => preg_quote($e, '/'), $extensions));

            if (preg_match_all('/(["\'`(])((?:https?:)?\/{0,2}[^"\'`()\s<>{}]*\.(?:' . $ext . '))(?=[?#"\'`)\s])/i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($matches as $match) {
                    $add($match[2][0], 'quoted-path', $match[2][1]);
                }
            }

            // Markdown links and images: ![alt](/uploads/file.jpg).
            if (preg_match_all('/\]\(\s*<?([^)\s>]+\.(?:' . $ext . '))(?:[?#][^)\s>]*)?>?(?:\s+"[^"]*")?\s*\)/i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($matches as $match) {
                    $add($match[1][0], 'markdown-link', $match[1][1]);
                }
            }
        }

        return $found;
    }

    /**
     * File names (not paths) written in text, such as `company-logo.svg` in a Twig string.
     *
     * @param list<string> $extensions
     * @return list<array{filename: string, line: int}>
     */
    public static function filenames(string $text, array $extensions): array
    {
        if ($extensions === []) {
            return [];
        }

        $ext = implode('|', array_map(static fn(string $e): string => preg_quote($e, '/'), $extensions));
        $found = [];

        if (preg_match_all('/(?<![\w.\-%])([\w][\w.\-%]{0,250}\.(?:' . $ext . '))(?![\w])/iu', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as [$name, $offset]) {
                $found[] = ['filename' => rawurldecode($name), 'line' => self::lineAt($text, $offset)];
            }
        }

        return $found;
    }

    /**
     * The text values of content as Craft stores it (JSON), or the content itself when it isn't JSON.
     *
     * @return list<string>
     */
    public static function texts(string $content): array
    {
        $trimmed = ltrim($content);

        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return [$content];
        }

        $data = json_decode($content, true);

        if (!is_array($data)) {
            return [$content];
        }

        $texts = [];
        array_walk_recursive($data, static function(mixed $value) use (&$texts): void {
            if (is_string($value) && $value !== '') {
                $texts[] = $value;
            }
        });

        return $texts;
    }

    /**
     * The URLs of a `srcset` value: `a.jpg 1x, b.jpg 2x` or `a.jpg 400w, b.jpg 800w`.
     *
     * @return list<string>
     */
    public static function srcset(string $value): array
    {
        $urls = [];

        foreach (preg_split('/,(?=\s|$)|,(?=[^,]*\s\d)/', $value) ?: [] as $candidate) {
            $url = preg_split('/\s+/', trim($candidate))[0] ?? '';

            if ($url !== '') {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    public static function lineAt(string $text, int $offset): int
    {
        return substr_count($text, "\n", 0, max(0, min($offset, strlen($text)))) + 1;
    }

    /**
     * @param array<int, array{0: string, 1: int}> $match
     * @param list<int> $groups
     * @return array{0: string, 1: int}
     */
    private static function firstGroup(array $match, array $groups): array
    {
        foreach ($groups as $group) {
            if (isset($match[$group]) && $match[$group][1] !== -1) {
                return [stripslashes($match[$group][0]), $match[$group][1]];
            }
        }

        return ['', 0];
    }
}
