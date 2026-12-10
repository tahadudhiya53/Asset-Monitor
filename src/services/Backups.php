<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\base\FsInterface;
use craft\elements\Asset;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\errors\CleanupException;
use Tahadudhiya\AssetMonitor\helpers\PathGuard;
use yii\base\Component;

/**
 * Private backup storage for the recycle bin: `storage/asset-monitor/backups` (outside the web
 * root, never served), or a Craft filesystem without public URLs chosen in the settings.
 *
 * Every backup is verified after writing: it is read back and its SHA-256 must equal the original
 * file's, or the backup is removed and nothing else happens. Backups are only ever reachable
 * through the permission-checked download action.
 */
class Backups extends Component
{
    public const LOCAL = 'local';

    /** Bytes kept free on the backup disk beyond the file itself. */
    private const FREE_MARGIN = 52428800;

    /** @var array<string, string|null> */
    private array $probes = [];

    /** Where new backups go: `local` or `fs:<handle>`. */
    public function currentLocation(): string
    {
        $handle = AssetMonitor::getInstance()->getSettings()->backupFs;

        return $handle ? "fs:$handle" : self::LOCAL;
    }

    public function localRoot(): string
    {
        return rtrim((string)Craft::getAlias('@storage'), '/\\') . DIRECTORY_SEPARATOR . 'asset-monitor' . DIRECTORY_SEPARATOR . 'backups';
    }

    /**
     * Why backups can't be written to a location now, or null when they can. Checks it is private,
     * writable (a small file is written, read back and removed), and has room for $bytes.
     */
    public function problem(int $bytes, ?string $location = null): ?string
    {
        $location ??= $this->currentLocation();

        if (!array_key_exists($location, $this->probes)) {
            $this->probes[$location] = $this->probe($location);
        }

        if ($this->probes[$location] !== null) {
            return $this->probes[$location];
        }

        if ($location === self::LOCAL) {
            $free = @disk_free_space($this->localRoot());

            if ($free !== false && $free < $bytes + self::FREE_MARGIN) {
                return Craft::t('asset-monitor', 'There is not enough free space for the backup.');
            }
        }

        return null;
    }

    private function probe(string $location): ?string
    {
        try {
            if ($location === self::LOCAL) {
                $root = $this->localRoot();
                FileHelper::createDirectory($root);
                $webroot = Craft::getAlias('@webroot', false);
                $realRoot = realpath($root);

                if ($webroot !== false && $realRoot !== false && ($real = realpath($webroot)) !== false && str_starts_with($realRoot . '/', rtrim($real, '/') . '/')) {
                    return Craft::t('asset-monitor', 'The backup folder is inside the web root, where it could be downloaded. Move Craft’s storage folder or choose a backup filesystem.');
                }
            } else {
                $fs = $this->fs($location);

                if ($fs->hasUrls) {
                    return Craft::t('asset-monitor', 'The backup filesystem has public URLs. Choose one without.');
                }
            }

            $name = '.probe-' . StringHelper::randomString(12);
            $this->writeString($location, $name, 'asset-monitor');
            $read = $this->readString($location, $name);
            $this->delete($location, $name);

            return $read === 'asset-monitor' ? null : Craft::t('asset-monitor', 'The backup location could not be read back.');
        } catch (\Throwable $exception) {
            return Craft::t('asset-monitor', 'The backup location can’t be written to: {error}', ['error' => Inventory::safeMessage($exception)]);
        }
    }

    /**
     * Copies an asset's file to the backup location and verifies it.
     *
     * @return array{location: string, path: string, hash: string, size: int}
     * @throws CleanupException when the file can't be copied or the copy doesn't match.
     */
    public function store(Asset $asset, string $expectedHash): array
    {
        $location = $this->currentLocation();
        $path = date('Y/m') . '/' . $asset->uid . '-' . substr($expectedHash, 0, 12) . '/' . self::safeName($asset->getFilename());

        $problem = $this->problem((int)$asset->size, $location);

        if ($problem !== null) {
            throw new CleanupException($problem);
        }

        try {
            $source = $asset->getVolume()->getFileStream($asset->getPath());
            $this->writeStream($location, $path, $source);
        } catch (CleanupException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->deleteQuietly($location, $path);

            throw new CleanupException(Craft::t('asset-monitor', 'The file could not be copied to the backup: {error}', ['error' => Inventory::safeMessage($exception)]), 0, $exception);
        }

        try {
            $hash = Hashes::hashStream($this->readStream($location, $path));
        } catch (\Throwable $exception) {
            $this->deleteQuietly($location, $path);

            throw new CleanupException(Craft::t('asset-monitor', 'The backup could not be read back: {error}', ['error' => Inventory::safeMessage($exception)]), 0, $exception);
        }

        if (!hash_equals($expectedHash, $hash)) {
            $this->deleteQuietly($location, $path);

            throw new CleanupException(Craft::t('asset-monitor', 'The backup does not match the original file, so nothing was removed.'));
        }

        return ['location' => $location, 'path' => $path, 'hash' => $hash, 'size' => (int)$asset->size];
    }

    /**
     * Copies a file with no asset (an unindexed file) to the backup location and verifies it.
     *
     * @return array{location: string, path: string, hash: string, size: int}
     * @throws CleanupException
     */
    public function storeFile(\craft\models\Volume $volume, string $path, string $expectedHash, int $size): array
    {
        $location = $this->currentLocation();
        $backupPath = date('Y/m') . '/unindexed-' . $volume->handle . '-' . substr(sha1($path), 0, 10) . '-' . substr($expectedHash, 0, 12) . '/' . self::safeName(basename($path));
        $problem = $this->problem($size, $location);

        if ($problem !== null) {
            throw new CleanupException($problem);
        }

        try {
            $this->writeStream($location, $backupPath, $volume->getFileStream($path));
            $hash = Hashes::hashStream($this->readStream($location, $backupPath));
        } catch (\Throwable $exception) {
            $this->deleteQuietly($location, $backupPath);

            throw new CleanupException(Craft::t('asset-monitor', 'The file could not be copied to the backup: {error}', ['error' => Inventory::safeMessage($exception)]), 0, $exception);
        }

        if (!hash_equals($expectedHash, $hash)) {
            $this->deleteQuietly($location, $backupPath);

            throw new CleanupException(Craft::t('asset-monitor', 'The backup does not match the original file, so nothing was removed.'));
        }

        return ['location' => $location, 'path' => $backupPath, 'hash' => $hash, 'size' => $size];
    }

    /**
     * Verifies a stored backup still matches its hash.
     */
    public function verify(string $location, string $path, string $hash): bool
    {
        try {
            return hash_equals($hash, Hashes::hashStream($this->readStream($location, $path)));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return resource
     */
    public function readStream(string $location, string $path)
    {
        $this->assertPath($path);

        if ($location === self::LOCAL) {
            $full = $this->localRoot() . DIRECTORY_SEPARATOR . $path;
            $stream = @fopen($full, 'rb');

            if ($stream === false) {
                throw new CleanupException(Craft::t('asset-monitor', 'The backup file could not be opened.'));
            }

            return $stream;
        }

        return $this->fs($location)->getFileStream($path);
    }

    public function exists(string $location, string $path): bool
    {
        $this->assertPath($path);

        if ($location === self::LOCAL) {
            return is_file($this->localRoot() . DIRECTORY_SEPARATOR . $path);
        }

        return $this->fs($location)->fileExists($path);
    }

    public function delete(string $location, string $path): void
    {
        $this->assertPath($path);

        if ($location === self::LOCAL) {
            $full = $this->localRoot() . DIRECTORY_SEPARATOR . $path;

            if (is_file($full) && !@unlink($full)) {
                throw new CleanupException(Craft::t('asset-monitor', 'The backup file could not be deleted.'));
            }

            // Remove the item's own folder once empty, never the backup root.
            $dir = dirname($full);

            if ($dir !== $this->localRoot() && is_dir($dir) && count((array)@scandir($dir)) <= 2) {
                @rmdir($dir);
            }

            return;
        }

        $this->fs($location)->deleteFile($path);
    }

    /**
     * Writes a text file (a manifest) to a backup location.
     */
    public function writeString(string $location, string $path, string $contents): void
    {
        $this->assertPath($path);

        if ($location === self::LOCAL) {
            $full = $this->localRoot() . DIRECTORY_SEPARATOR . $path;
            FileHelper::createDirectory(dirname($full));

            if (@file_put_contents($full, $contents, LOCK_EX) === false) {
                throw new CleanupException(Craft::t('asset-monitor', 'The file could not be written to the backup location.'));
            }

            return;
        }

        $this->fs($location)->write($path, $contents);
    }

    private function readString(string $location, string $path): string
    {
        $stream = $this->readStream($location, $path);

        try {
            return (string)stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $source Closed afterwards.
     */
    private function writeStream(string $location, string $path, $source): void
    {
        $this->assertPath($path);

        try {
            if ($location === self::LOCAL) {
                $full = $this->localRoot() . DIRECTORY_SEPARATOR . $path;
                FileHelper::createDirectory(dirname($full));
                $target = @fopen($full, 'xb');

                if ($target === false) {
                    throw new CleanupException(Craft::t('asset-monitor', 'The backup file could not be created.'));
                }

                try {
                    if (stream_copy_to_stream($source, $target) === false) {
                        throw new CleanupException(Craft::t('asset-monitor', 'The file could not be copied to the backup.'));
                    }

                    fflush($target);
                } finally {
                    fclose($target);
                }

                return;
            }

            $this->fs($location)->writeFileFromStream($path, $source);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
    }

    private function deleteQuietly(string $location, string $path): void
    {
        try {
            $this->delete($location, $path);
        } catch (\Throwable $exception) {
            Craft::warning("Asset Monitor could not remove the incomplete backup $path: " . $exception->getMessage(), __METHOD__);
        }
    }

    private function fs(string $location): FsInterface
    {
        $handle = substr($location, 3);
        $fs = str_starts_with($location, 'fs:') ? Craft::$app->getFs()->getFilesystemByHandle($handle) : null;

        if ($fs === null) {
            throw new CleanupException(Craft::t('asset-monitor', 'The backup filesystem “{handle}” no longer exists.', ['handle' => $handle]));
        }

        return $fs;
    }

    private function assertPath(string $path): void
    {
        if (!PathGuard::isSafeRelativePath($path)) {
            throw new CleanupException('Unsafe backup path.');
        }
    }

    /** A file name safe on any filesystem: no separators, control characters or leading dots. */
    public static function safeName(string $name): string
    {
        $name = (string)preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/', '-', $name);
        $name = ltrim($name, '.');

        return mb_substr($name === '' ? 'file' : $name, 0, 200);
    }
}
