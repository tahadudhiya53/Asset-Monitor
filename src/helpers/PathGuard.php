<?php

namespace Tahadudhiya\AssetMonitor\helpers;

use Craft;

/**
 * Keeps file reading inside the directories it was allowed: every path is resolved with
 * `realpath()` (so `..` and symbolic links can't lead elsewhere) and must sit inside the root.
 * Directories and files that are never worth reading, or must never be read (secrets, Git, caches,
 * dependencies, environment files), are excluded whatever the settings say.
 */
final class PathGuard
{
    /** Directory names never entered. */
    public const EXCLUDED_DIRECTORIES = ['vendor', 'node_modules', '.git', '.svn', '.hg', '.idea', '.vscode', '.ddev', '.github', 'storage', 'cpresources', 'cache', '.cache', 'runtime', 'backups', 'logs', 'tmp', 'temp', 'bower_components', '.nuxt', '.next', 'dist-cache'];

    /** File names never read, matched case-insensitively. */
    private const EXCLUDED_FILES = ['/^\.env(\..*)?$/i', '/^\.htpasswd$/i', '/^\.htaccess$/i', '/^license\.key$/i', '/\.(pem|key|crt|p12|pfx|sql|sqlite|db|log|lock|bak|swp)$/i', '/^composer\.(json|lock)$/i', '/^package-lock\.json$/i', '/^yarn\.lock$/i', '/^id_(rsa|dsa|ecdsa|ed25519)/i', '/secret/i', '/credential/i', '/password/i'];

    private string $root;

    /** @var list<string> */
    private array $excluded;

    /**
     * @param list<string> $excluded Extra directory names, or paths relative to the root, to skip.
     */
    public function __construct(string $root, array $excluded = [])
    {
        $real = realpath($root);
        $this->root = $real === false ? '' : rtrim(str_replace('\\', '/', $real), '/');
        $this->excluded = array_values(array_filter(array_map(static fn(string $path): string => trim(str_replace('\\', '/', $path), '/'), $excluded)));
    }

    /**
     * @param list<string> $excluded
     */
    public static function forProject(array $excluded = []): self
    {
        return new self((string)Craft::getAlias('@root'), $excluded);
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * The real path of a directory (an alias or a path, relative to the root or absolute) if it
     * exists inside the root; null otherwise.
     */
    public function resolveDirectory(string $path): ?string
    {
        if ($this->root === '' || str_contains($path, "\0")) {
            return null;
        }

        if (str_starts_with($path, '@')) {
            $alias = Craft::getAlias($path, false);

            if ($alias === false) {
                return null;
            }

            $path = $alias;
        } elseif (!str_starts_with($path, '/') && !preg_match('/^[a-zA-Z]:[\\\\\/]/', $path)) {
            $path = $this->root . '/' . $path;
        }

        $real = realpath($path);

        if ($real === false || !is_dir($real)) {
            return null;
        }

        $real = rtrim(str_replace('\\', '/', $real), '/');

        return $this->contains($real) ? $real : null;
    }

    /** Whether a real path is the root or inside it. */
    public function contains(string $realPath): bool
    {
        $realPath = rtrim(str_replace('\\', '/', $realPath), '/');

        return $this->root !== '' && ($realPath === $this->root || str_starts_with($realPath, $this->root . '/'));
    }

    /** The path relative to the root, for evidence: never an absolute server path. */
    public function relative(string $realPath): string
    {
        $realPath = str_replace('\\', '/', $realPath);

        return $this->contains($realPath) ? ltrim(substr($realPath, strlen($this->root)), '/') : basename($realPath);
    }

    /** Whether a directory must not be entered. */
    public function isExcludedDirectory(string $realPath): bool
    {
        $name = basename($realPath);

        if (in_array(strtolower($name), self::EXCLUDED_DIRECTORIES, true) || (str_starts_with($name, '.') && $name !== '.well-known')) {
            return true;
        }

        $relative = $this->relative($realPath);

        foreach ($this->excluded as $excluded) {
            if ($name === $excluded || $relative === $excluded || str_starts_with($relative . '/', $excluded . '/')) {
                return true;
            }
        }

        return false;
    }

    /** Whether a file must not be read, by its name. */
    public static function isExcludedFile(string $name): bool
    {
        foreach (self::EXCLUDED_FILES as $pattern) {
            if (preg_match($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A file's real path, if it may be read: inside the root, not a link out of it, and not an
     * excluded name. Null otherwise.
     */
    public function readableFile(string $path): ?string
    {
        $real = realpath($path);

        if ($real === false || !is_file($real) || !$this->contains($real) || self::isExcludedFile(basename($real))) {
            return null;
        }

        return str_replace('\\', '/', $real);
    }

    /**
     * Whether a relative path is safe inside a ZIP archive or a backup location: no absolute
     * path, no `..`, no NUL or control characters.
     */
    public static function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[a-zA-Z]:/', $path) || preg_match('/[\x00-\x1f]/', $path)) {
            return false;
        }

        foreach (preg_split('#[/\\\\]#', $path) ?: [] as $segment) {
            if ($segment === '..' || $segment === '.') {
                return false;
            }
        }

        return true;
    }
}
