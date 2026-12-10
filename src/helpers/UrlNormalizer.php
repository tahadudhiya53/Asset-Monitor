<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * Turns the many ways a URL to a file is written into one comparable form: scheme and host in
 * lower case, no query string or fragment, percent-encoding decoded, `.` and `..` resolved, and
 * no trailing slash. Pure: no Craft, no network.
 */
final class UrlNormalizer
{
    /**
     * Normalises a URL or path. Relative values are resolved against $base when one is given;
     * otherwise a value that is neither absolute nor root-relative is returned as a bare path.
     * Returns null for values that can't name a file (data:, mailto:, javascript:, empty).
     */
    public static function normalize(string $url, ?string $base = null): ?string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $url = trim($url, "\"' \t\n\r");

        if ($url === '' || preg_match('/^(data|mailto|tel|javascript|blob|about):/i', $url)) {
            return null;
        }

        // Template expressions and placeholders are not URLs.
        if (str_contains($url, '{{') || str_contains($url, '{%') || str_contains($url, '${')) {
            return null;
        }

        $url = preg_replace('/[?#].*$/s', '', $url) ?? '';

        if ($url === '') {
            return null;
        }

        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }

        if ($base !== null && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = self::resolve($url, $base);
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return null;
        }

        $path = self::decode($parts['path'] ?? '');
        $path = self::removeDotSegments($path);

        if (isset($parts['host'])) {
            $scheme = strtolower($parts['scheme'] ?? 'https');
            $host = strtolower($parts['host']);
            $port = isset($parts['port']) && !in_array([$scheme, $parts['port']], [['http', 80], ['https', 443]], true) ? ':' . $parts['port'] : '';

            return rtrim("$scheme://$host$port" . ($path === '' ? '/' : $path), '/') ?: "$scheme://$host$port";
        }

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** The path part of a normalised URL: everything after the host, or the value itself. */
    public static function path(string $normalized): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/]+(/.*)?$#i', $normalized, $match)) {
            return $match[1] ?? '/';
        }

        return $normalized;
    }

    /** The host (with a port other than the default) of an absolute URL, in lower case. */
    public static function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return is_string($host) && $host !== '' ? strtolower($host) . ($port ? ":$port" : '') : null;
    }

    private static function resolve(string $relative, string $base): string
    {
        if (str_starts_with($relative, '/')) {
            $origin = preg_match('#^([a-z][a-z0-9+.-]*://[^/]+)#i', $base, $match) ? $match[1] : '';

            return $origin . $relative;
        }

        $base = preg_replace('/[?#].*$/s', '', $base) ?? '';
        $directory = str_ends_with($base, '/') ? $base : (preg_replace('#/[^/]*$#', '/', $base) ?? '');

        if (!str_contains($directory, '/')) {
            $directory .= '/';
        }

        return $directory . $relative;
    }

    /**
     * Percent-decodes, repeatedly for doubly encoded values, but never decodes a slash or a NUL
     * into the path: an encoded separator would otherwise change which folder it names.
     */
    private static function decode(string $path): string
    {
        for ($i = 0; $i < 3 && preg_match('/%[0-9a-f]{2}/i', $path); $i++) {
            $decoded = preg_replace_callback('/%([0-9a-f]{2})/i', static function(array $match): string {
                $char = chr((int)hexdec($match[1]));

                return in_array($char, ['/', '\\', "\0"], true) ? '' : $char;
            }, $path) ?? $path;

            if ($decoded === $path) {
                break;
            }

            $path = $decoded;
        }

        return str_replace('\\', '/', $path);
    }

    private static function removeDotSegments(string $path): string
    {
        $absolute = str_starts_with($path, '/');
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);
                continue;
            }

            $segments[] = $segment;
        }

        return ($absolute ? '/' : '') . implode('/', $segments);
    }
}
