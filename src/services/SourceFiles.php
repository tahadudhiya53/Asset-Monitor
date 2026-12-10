<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\helpers\PathGuard;
use yii\base\Component;

/**
 * The template and source files the template detector may read: those under the configured
 * directories, inside the project, with an allowed extension, and not excluded. Symbolic links
 * leading outside the project are never followed; secrets, dependencies, Git and caches are never
 * entered ({@see PathGuard}).
 */
class SourceFiles extends Component
{
    /** Most files read; beyond it the scan warns and the detector does not complete. */
    public const MAX_FILES = 50000;

    /** @var array{files: list<string>, truncated: bool}|null */
    private ?array $cache = null;

    /**
     * Sorted real paths of every readable source file.
     *
     * @return array{files: list<string>, truncated: bool}
     */
    public function list(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $settings = AssetMonitor::getInstance()->getSettings();
        $guard = $this->guard();
        $extensions = array_flip($settings->sourceExtensions);
        $files = [];
        $truncated = false;

        foreach ($settings->sourcePaths as $path) {
            $directory = $guard->resolveDirectory($path);

            if ($directory === null) {
                Craft::warning("Asset Monitor skipped the source directory “{$path}”: it is not a directory inside the project.", __METHOD__);
                continue;
            }

            $stack = [$directory];

            while ($stack !== []) {
                $current = array_pop($stack);
                $entries = @scandir($current);

                if ($entries === false) {
                    continue;
                }

                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    $full = $current . '/' . $entry;
                    $real = realpath($full);

                    if ($real === false || !$guard->contains($real)) {
                        continue;
                    }

                    if (is_dir($real)) {
                        if (!$guard->isExcludedDirectory($real)) {
                            $stack[] = $real;
                        }

                        continue;
                    }

                    if (!isset($extensions[strtolower(pathinfo($entry, PATHINFO_EXTENSION))]) || PathGuard::isExcludedFile($entry)) {
                        continue;
                    }

                    $files[str_replace('\\', '/', $real)] = true;

                    if (count($files) >= self::MAX_FILES) {
                        $truncated = true;
                        break 3;
                    }
                }
            }
        }

        $list = array_keys($files);
        sort($list, SORT_STRING);

        return $this->cache = ['files' => $list, 'truncated' => $truncated];
    }

    /**
     * A fingerprint of the files' names, sizes and dates: it changes when any is added, removed
     * or edited.
     */
    public function fingerprint(): string
    {
        $guard = $this->guard();
        $lines = [];

        foreach ($this->list()['files'] as $file) {
            $stat = @stat($file);
            $lines[] = $guard->relative($file) . '|' . ($stat['size'] ?? 0) . '|' . ($stat['mtime'] ?? 0);
        }

        return sha1(implode("\n", $lines));
    }

    public function guard(): PathGuard
    {
        return PathGuard::forProject(AssetMonitor::getInstance()->getSettings()->excludedSourcePaths);
    }

    public function reset(): void
    {
        $this->cache = null;
    }
}
