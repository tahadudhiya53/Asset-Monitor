<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * Maps a normalised URL or path to the volume and path in it that it names, using each volume's
 * base URLs. Pure: the roots are given, and no database or filesystem is read.
 *
 * Image transforms live in a folder named after the transform, starting with an underscore,
 * next to the original (`/uploads/photos/_hero/beach.jpg`, or
 * `/uploads/photos/_800x600_crop_center-center_82_none/beach.webp`). Such URLs resolve to the
 * original; when the transform changed the format, only the name without extension is known.
 */
final class AssetPathResolver
{
    /** @var list<array{volumeId: int, prefix: string, absolute: bool}> Longest prefix first. */
    private array $roots = [];

    /**
     * @param array<int, list<string>> $volumeUrls Each volume's base URLs (absolute or root-relative).
     */
    public function __construct(array $volumeUrls)
    {
        foreach ($volumeUrls as $volumeId => $urls) {
            foreach ($urls as $url) {
                $normalized = UrlNormalizer::normalize($url);

                if ($normalized === null || $normalized === '' || $normalized === '/') {
                    continue;
                }

                $absolute = (bool)preg_match('#^[a-z][a-z0-9+.-]*://#i', $normalized);
                $this->roots[] = ['volumeId' => (int)$volumeId, 'prefix' => rtrim($normalized, '/') . '/', 'absolute' => $absolute];

                // An absolute base URL also matches its root-relative form, as templates write it.
                if ($absolute) {
                    $path = UrlNormalizer::path($normalized);

                    if ($path !== '' && $path !== '/') {
                        $this->roots[] = ['volumeId' => (int)$volumeId, 'prefix' => rtrim($path, '/') . '/', 'absolute' => false];
                    }
                }
            }
        }

        usort($this->roots, static fn(array $a, array $b): int => strlen($b['prefix']) <=> strlen($a['prefix']));
    }

    public function hasRoots(): bool
    {
        return $this->roots !== [];
    }

    /**
     * The root-relative base paths of every volume (or one volume), such as `/uploads/`: what
     * stored text must contain to possibly hold a URL to an asset.
     *
     * @return list<string>
     */
    public function pathPrefixes(?int $volumeId = null): array
    {
        $prefixes = [];

        foreach ($this->roots as $root) {
            if (!$root['absolute'] && ($volumeId === null || $root['volumeId'] === $volumeId)) {
                $prefixes[] = $root['prefix'];
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * @return array{volumeId: int, folderPath: string, filename: string, transform: bool, anyExtension: bool}|null
     */
    public function resolve(string $normalizedUrl): ?array
    {
        $isAbsolute = (bool)preg_match('#^[a-z][a-z0-9+.-]*://#i', $normalizedUrl);

        foreach ($this->roots as $root) {
            $candidate = $normalizedUrl;

            if ($isAbsolute && !$root['absolute']) {
                $candidate = UrlNormalizer::path($normalizedUrl);
            } elseif (!$isAbsolute && $root['absolute']) {
                continue;
            }

            if (!str_starts_with($candidate, $root['prefix'])) {
                continue;
            }

            $relative = substr($candidate, strlen($root['prefix']));

            if ($relative === '' || str_ends_with($relative, '/')) {
                return null;
            }

            $segments = explode('/', $relative);
            $filename = array_pop($segments);
            $transform = false;

            if ($segments !== [] && str_starts_with(end($segments), '_')) {
                array_pop($segments);
                $transform = true;
            }

            return [
                'volumeId' => $root['volumeId'],
                'folderPath' => $segments === [] ? '' : implode('/', $segments) . '/',
                'filename' => $filename,
                'transform' => $transform,
                // A transform may have changed the format (a .jpg served as .webp).
                'anyExtension' => $transform,
            ];
        }

        return null;
    }
}
