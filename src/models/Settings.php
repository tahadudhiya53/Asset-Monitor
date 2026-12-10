<?php

namespace Tahadudhiya\AssetMonitor\models;

use Craft;
use craft\base\Model;
use craft\validators\ArrayValidator;
use Tahadudhiya\AssetMonitor\helpers\UrlGuard;

/**
 * Asset Monitor's configuration. Craft keeps it in project config, and `config/asset-monitor.php`
 * overrides any of it.
 *
 * Some safety rules are not settings at all and cannot be turned off here or in the config file:
 * a verified backup before anything is removed, drafts and revisions keeping their assets, an
 * uncertain or stale result never authorising cleanup, and protection rules always applying. The
 * limits below can only make cleanup stricter than those rules, never looser.
 */
class Settings extends Model
{
    public const SCHEDULES = ['manual', 'daily', 'weekly', 'monthly'];
    public const REPORT_FREQUENCIES = ['none', 'daily', 'weekly', 'monthly'];

    /** Asset kinds grouped for oversized thresholds; every other kind uses "other". */
    public const SIZE_GROUPS = ['image', 'document', 'video', 'audio', 'archive', 'other'];

    // General

    /** Whether `asset-monitor/schedule/run` (run by cron) starts scans on {@see $scanSchedule}. */
    public bool $autoScan = false;

    /** manual, daily, weekly or monthly. */
    public string $scanSchedule = 'weekly';

    /** What a scheduled scan does: full or incremental. */
    public string $scheduledScanType = 'full';

    /** The hours (0–23, in the site's timezone) scheduled scans may start in. */
    public int $scanWindowStart = 1;
    public int $scanWindowEnd = 5;

    /**
     * Handles of volumes to scan. Empty: every volume.
     *
     * @var list<string>
     */
    public array $volumes = [];

    /** @var list<string> Handles of volumes never scanned. */
    public array $excludedVolumes = [];

    /**
     * Folders never scanned, as `volumeHandle:folder/path/`. Their assets stay "not scanned".
     *
     * @var list<string>
     */
    public array $excludedFolders = [];

    public int $pageSize = 50;

    // Usage detection

    /** Rich text, reference tags and asset URLs in field content. Off makes every asset uncertain. */
    public bool $scanContent = true;

    /** Asset URLs and paths in field content (reference tags are always read with content). */
    public bool $scanContentUrls = true;

    /** Templates and other source files in {@see $sourcePaths}. */
    public bool $scanTemplates = true;

    /**
     * Directories scanned for templates and source code: aliases such as `@templates`, or paths
     * inside the project. Nothing outside the project root is ever read.
     *
     * @var list<string>
     */
    public array $sourcePaths = ['@templates'];

    /** @var list<string> Directory names or project-relative paths never scanned, on top of the built-in list. */
    public array $excludedSourcePaths = [];

    /** @var list<string> File extensions the source scan reads. */
    public array $sourceExtensions = ['twig', 'html', 'htm', 'css', 'scss', 'sass', 'less', 'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'json', 'php', 'vue', 'svelte', 'md'];

    /** Source files larger than this (bytes) are skipped, with a warning. */
    public int $maxSourceFileSize = 2097152;

    /**
     * Whether template asset queries that depend on runtime values (`craft.assets().volume('x')`
     * with a variable filename, say) make the assets they could return uncertain. On by default;
     * turning it off is only safe when those queries are known to be harmless.
     */
    public bool $dynamicReferencesUncertain = true;

    // Website crawl

    public bool $frontendScanEnabled = false;

    /** @var list<string> Hosts the crawl may request, such as `www.example.com`. Nothing else is fetched. */
    public array $frontendDomains = [];

    /** @var list<string> Pages the crawl starts from. */
    public array $frontendStartUrls = [];

    /** @var list<string> Sitemaps whose pages are crawled. */
    public array $frontendSitemaps = [];

    public int $crawlDepth = 3;
    public int $crawlMaxPages = 200;

    /** Seconds per request. */
    public int $crawlTimeout = 10;

    /** Milliseconds between requests. */
    public int $crawlDelay = 500;

    /** Largest page or stylesheet read, in bytes. */
    public int $crawlMaxBytes = 3145728;

    /**
     * Whether the crawl may reach hosts that resolve to private or local addresses. Off: only
     * public addresses. Config file only, never the control panel: turn it on for a local
     * development site whose domain resolves to 127.0.0.1.
     */
    public bool $crawlAllowPrivateNetwork = false;

    // Storage

    /** Total original asset storage, in MB, above which the dashboard warns. Null: no warning. */
    public ?int $storageWarningMb = null;

    /**
     * Sizes in MB above which an asset is oversized, by group ({@see SIZE_GROUPS}).
     *
     * @var array<string, mixed>
     */
    public array $oversizedThresholds = ['image' => 5, 'document' => 20, 'video' => 100, 'audio' => 25, 'archive' => 100, 'other' => 50];

    /**
     * Per-volume overrides of {@see $oversizedThresholds}: volume handle => group => MB.
     *
     * @var array<mixed>
     */
    public array $volumeOversizedThresholds = [];

    /** Whether files of the same size are hashed (SHA-256) to find exact duplicates. */
    public bool $hashDuplicates = true;

    /** Whether files on remote filesystems are hashed too: each one is downloaded once to hash it. */
    public bool $hashRemoteFiles = true;

    /** Files larger than this (MB) are not hashed. */
    public int $maxHashFileSizeMb = 2048;

    /** Whether each volume's storage is listed to find files without an asset. */
    public bool $findUnindexedFiles = true;

    /** Whether storage that is not on this server is listed too (one request per page of files). */
    public bool $listRemoteFilesystems = true;

    /** Whether files of image transforms are counted, while listing storage, apart from originals. */
    public bool $reportTransforms = true;

    /** @var list<string> Extensions reported as unexpected when found on an asset. */
    public array $unexpectedExtensions = ['php', 'phtml', 'phar', 'exe', 'sh', 'bat', 'cmd', 'js', 'html', 'htm', 'shtml', 'cgi', 'pl', 'py', 'jsp', 'asp', 'aspx'];

    // Cleanup

    /** Whether people with the permission may move assets to the recycle bin at all. */
    public bool $cleanupEnabled = true;

    /** Assets younger than this are never eligible. At least 1. */
    public int $minAssetAgeDays = 30;

    /** A scan older than this (hours) can't authorise cleanup. */
    public int $maxScanAgeHours = 24;

    /**
     * Handle of a Craft filesystem for backups. It must not have public URLs and must not belong
     * to a volume. Empty: `storage/asset-monitor/backups`, which is never public.
     */
    public ?string $backupFs = null;

    /** Days an asset stays in the recycle bin before it may be permanently deleted. */
    public int $recycleRetentionDays = 30;

    /** Most assets moved to the recycle bin in one operation. */
    public int $maxBulkCleanup = 100;

    /** Whether `asset-monitor/recycle-bin/purge --expired` also runs from the schedule. Off by default. */
    public bool $autoPurge = false;

    // Performance

    /** Assets read per queue job while scanning. */
    public int $scanBatchSize = 100;

    /** Content rows (relations, field content) read per queue job. */
    public int $contentBatchSize = 500;

    /** Files hashed per queue job. */
    public int $hashBatchSize = 25;

    /** Source files read per queue job. */
    public int $sourceBatchSize = 200;

    /** Pages crawled per queue job. */
    public int $crawlBatchSize = 10;

    /** Milliseconds between requests to remote storage while checking or hashing files. */
    public int $remoteRequestDelay = 0;

    /** Times a failed scan job is retried. */
    public int $retryLimit = 3;

    /** Seconds a scan job may run before the queue gives up on it. */
    public int $jobTimeout = 900;

    /** Most rows one CSV export holds. */
    public int $maxExportRows = 100000;

    /** CSV exports up to this many rows download at once; bigger ones are prepared in the queue. */
    public int $directExportRows = 5000;

    /** Most files and bytes (MB) in a ZIP export. */
    public int $maxZipFiles = 200;
    public int $maxZipMb = 512;

    /** Days generated exports are kept. */
    public int $exportRetentionDays = 7;

    /** Days the audit log keeps entries. 0 keeps them forever. */
    public int $logRetentionDays = 365;

    // Notifications

    public bool $notifyScanComplete = false;
    public bool $notifyScanFailure = true;
    public bool $notifyStorageThreshold = true;
    public bool $notifyCleanup = false;

    /** none, daily, weekly or monthly. */
    public string $reportFrequency = 'none';

    /** @var list<string> Email addresses notifications and reports go to. None: nothing is sent. */
    public array $reportRecipients = [];

    /** The size in bytes above which an asset of a size group is oversized, in a volume. */
    public function oversizedThresholdFor(string $group, ?string $volumeHandle): float
    {
        $mb = $this->volumeOversizedThresholds[$volumeHandle ?? ''][$group]
            ?? $this->oversizedThresholds[$group]
            ?? $this->oversizedThresholds['other']
            ?? 50;

        return (float)$mb * 1024 * 1024;
    }

    public function fields(): array
    {
        // Saved to project config from the control panel; this one is only read from the config file.
        $fields = parent::fields();
        unset($fields['crawlAllowPrivateNetwork']);

        return $fields;
    }

    protected function defineRules(): array
    {
        $lists = ['volumes', 'excludedVolumes', 'excludedFolders', 'sourcePaths', 'excludedSourcePaths', 'sourceExtensions', 'frontendDomains', 'frontendStartUrls', 'frontendSitemaps', 'reportRecipients', 'unexpectedExtensions'];

        return [
            [$lists, 'filter', 'filter' => [self::class, 'normalizeList']],
            [['sourceExtensions', 'unexpectedExtensions'], 'filter', 'filter' => static fn(array $list): array => array_values(array_unique(array_map(static fn(string $ext): string => strtolower(ltrim($ext, '.')), $list)))],
            [['autoScan', 'scanContent', 'scanContentUrls', 'scanTemplates', 'dynamicReferencesUncertain', 'frontendScanEnabled', 'crawlAllowPrivateNetwork', 'hashDuplicates', 'hashRemoteFiles', 'findUnindexedFiles', 'listRemoteFilesystems', 'reportTransforms', 'cleanupEnabled', 'autoPurge', 'notifyScanComplete', 'notifyScanFailure', 'notifyStorageThreshold', 'notifyCleanup'], 'boolean'],
            [['scanSchedule'], 'in', 'range' => self::SCHEDULES],
            [['scheduledScanType'], 'in', 'range' => ['full', 'incremental']],
            [['reportFrequency'], 'in', 'range' => self::REPORT_FREQUENCIES],
            [['scanWindowStart', 'scanWindowEnd'], 'integer', 'min' => 0, 'max' => 23],
            [['pageSize'], 'integer', 'min' => 10, 'max' => 500],
            [['maxSourceFileSize'], 'integer', 'min' => 1024, 'max' => 52428800],
            [['crawlDepth'], 'integer', 'min' => 0, 'max' => 10],
            [['crawlMaxPages'], 'integer', 'min' => 1, 'max' => 10000],
            [['crawlTimeout'], 'integer', 'min' => 1, 'max' => 60],
            [['crawlDelay'], 'integer', 'min' => 0, 'max' => 60000],
            [['crawlMaxBytes'], 'integer', 'min' => 10240, 'max' => 52428800],
            [['storageWarningMb'], 'integer', 'min' => 1],
            [['maxHashFileSizeMb'], 'integer', 'min' => 1, 'max' => 102400],
            // Cleanup limits: never below what keeps cleanup safe.
            [['minAssetAgeDays'], 'integer', 'min' => 1, 'max' => 3650],
            [['maxScanAgeHours'], 'integer', 'min' => 1, 'max' => 720],
            [['recycleRetentionDays'], 'integer', 'min' => 1, 'max' => 3650],
            [['maxBulkCleanup'], 'integer', 'min' => 1, 'max' => 500],
            [['scanBatchSize'], 'integer', 'min' => 10, 'max' => 1000],
            [['contentBatchSize'], 'integer', 'min' => 50, 'max' => 5000],
            [['hashBatchSize'], 'integer', 'min' => 1, 'max' => 500],
            [['sourceBatchSize'], 'integer', 'min' => 10, 'max' => 5000],
            [['crawlBatchSize'], 'integer', 'min' => 1, 'max' => 100],
            [['remoteRequestDelay'], 'integer', 'min' => 0, 'max' => 10000],
            [['retryLimit'], 'integer', 'min' => 1, 'max' => 10],
            [['jobTimeout'], 'integer', 'min' => 60, 'max' => 7200],
            [['maxExportRows'], 'integer', 'min' => 100, 'max' => 1000000],
            [['directExportRows'], 'integer', 'min' => 100, 'max' => 50000],
            [['maxZipFiles'], 'integer', 'min' => 1, 'max' => 5000],
            [['maxZipMb'], 'integer', 'min' => 1, 'max' => 10240],
            [['exportRetentionDays'], 'integer', 'min' => 1, 'max' => 90],
            [['logRetentionDays'], 'integer', 'min' => 0, 'max' => 36500],
            [['backupFs'], 'match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9_]*$/', 'skipOnEmpty' => true],
            [['backupFs'], 'validateBackupFs', 'skipOnEmpty' => true],
            [['volumes', 'excludedVolumes'], 'each', 'rule' => ['match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9_]*$/']],
            [['excludedFolders'], 'each', 'rule' => ['match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9_]*:[^\x00]*$/', 'message' => Craft::t('asset-monitor', 'Write each folder as volumeHandle:folder/path/.')]],
            [['sourceExtensions', 'unexpectedExtensions'], 'each', 'rule' => ['match', 'pattern' => '/^[a-z0-9]{1,16}$/']],
            [['sourcePaths', 'excludedSourcePaths'], 'each', 'rule' => ['match', 'pattern' => '/^[^\x00]{1,255}$/']],
            [['sourcePaths'], 'validateSourcePaths'],
            [['reportRecipients'], 'each', 'rule' => ['email']],
            [['frontendDomains'], 'each', 'rule' => ['match', 'pattern' => '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(:\d{1,5})?$/i', 'message' => Craft::t('asset-monitor', 'Write each domain as a host name, such as www.example.com.')]],
            [['frontendStartUrls', 'frontendSitemaps'], 'each', 'rule' => ['url', 'validSchemes' => ['https', 'http']]],
            [['frontendStartUrls', 'frontendSitemaps'], 'validateCrawlUrls'],
            [['frontendDomains'], 'required', 'when' => fn(): bool => $this->frontendScanEnabled, 'message' => Craft::t('asset-monitor', 'Add the domains the crawl may visit.')],
            [['frontendStartUrls'], 'required', 'when' => fn(): bool => $this->frontendScanEnabled && $this->frontendSitemaps === [], 'message' => Craft::t('asset-monitor', 'Add a start URL or a sitemap.')],
            [['oversizedThresholds'], 'validateThresholds'],
            [['volumeOversizedThresholds'], ArrayValidator::class],
            [['volumeOversizedThresholds'], 'validateVolumeThresholds'],
            [['scanWindowEnd'], 'compare', 'compareAttribute' => 'scanWindowStart', 'operator' => '!=', 'type' => 'number', 'message' => Craft::t('asset-monitor', 'The window must be at least an hour long.')],
        ];
    }

    public function validateBackupFs(string $attribute): void
    {
        $fs = Craft::$app->getFs()->getFilesystemByHandle((string)$this->backupFs);

        if ($fs === null) {
            $this->addError($attribute, Craft::t('asset-monitor', 'There is no filesystem with this handle.'));

            return;
        }

        if ($fs->hasUrls) {
            $this->addError($attribute, Craft::t('asset-monitor', 'Backups need a filesystem without public URLs.'));
        }

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            if ($volume->getFsHandle() === $fs->handle || $volume->getTransformFsHandle() === $fs->handle) {
                $this->addError($attribute, Craft::t('asset-monitor', 'Backups need a filesystem no volume uses.'));

                return;
            }
        }
    }

    public function validateSourcePaths(string $attribute): void
    {
        foreach ($this->sourcePaths as $path) {
            if (\Tahadudhiya\AssetMonitor\helpers\PathGuard::forProject()->resolveDirectory($path) === null) {
                $this->addError($attribute, Craft::t('asset-monitor', '“{path}” is not a directory inside the project.', ['path' => $path]));
            }
        }
    }

    public function validateCrawlUrls(string $attribute): void
    {
        foreach ($this->$attribute as $url) {
            $host = strtolower((string)parse_url($url, PHP_URL_HOST));
            $port = parse_url($url, PHP_URL_PORT);

            if (!UrlGuard::hostAllowed($host . ($port ? ":$port" : ''), $this->frontendDomains)) {
                $this->addError($attribute, Craft::t('asset-monitor', '“{url}” is not on one of the approved domains.', ['url' => $url]));
            }
        }
    }

    public function validateThresholds(string $attribute): void
    {
        foreach (self::SIZE_GROUPS as $group) {
            $value = $this->oversizedThresholds[$group] ?? null;

            if (!is_numeric($value) || (float)$value <= 0 || (float)$value > 1048576) {
                $this->addError($attribute, Craft::t('asset-monitor', 'Each size must be a number of MB above 0.'));

                return;
            }

            $this->oversizedThresholds[$group] = (float)$value;
        }

        $this->oversizedThresholds = array_intersect_key($this->oversizedThresholds, array_flip(self::SIZE_GROUPS));
    }

    public function validateVolumeThresholds(string $attribute): void
    {
        foreach ($this->volumeOversizedThresholds as $handle => $groups) {
            if (!is_string($handle) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $handle) || !is_array($groups)) {
                $this->addError($attribute, Craft::t('asset-monitor', 'Write overrides as volume handle => kind => MB.'));

                return;
            }

            foreach ($groups as $group => $value) {
                if (!in_array($group, self::SIZE_GROUPS, true) || !is_numeric($value) || (float)$value <= 0) {
                    $this->addError($attribute, Craft::t('asset-monitor', 'Write overrides as volume handle => kind => MB.'));

                    return;
                }
            }
        }
    }

    /**
     * A list from a form's textarea (one per line or comma-separated) or from config (an array):
     * trimmed, without blanks or duplicates.
     *
     * @return list<string>
     */
    public static function normalizeList(mixed $value): array
    {
        $items = is_array($value) ? $value : preg_split('/[\r\n,]+/', is_scalar($value) ? (string)$value : '');
        $items = array_map(static fn(mixed $item): string => is_scalar($item) ? trim((string)$item) : '', $items ?: []);

        return array_values(array_unique(array_filter($items, static fn(string $item): bool => $item !== '')));
    }

    public function attributeLabels(): array
    {
        return [
            'scanBatchSize' => Craft::t('asset-monitor', 'Assets read at a time'),
            'minAssetAgeDays' => Craft::t('asset-monitor', 'Minimum asset age'),
            'maxScanAgeHours' => Craft::t('asset-monitor', 'Maximum scan age'),
            'recycleRetentionDays' => Craft::t('asset-monitor', 'Recycle bin retention'),
            'maxBulkCleanup' => Craft::t('asset-monitor', 'Most assets per cleanup'),
            'backupFs' => Craft::t('asset-monitor', 'Backup filesystem'),
            'sourcePaths' => Craft::t('asset-monitor', 'Source directories'),
            'frontendDomains' => Craft::t('asset-monitor', 'Approved domains'),
            'frontendStartUrls' => Craft::t('asset-monitor', 'Start URLs'),
            'frontendSitemaps' => Craft::t('asset-monitor', 'Sitemaps'),
            'reportRecipients' => Craft::t('asset-monitor', 'Recipients'),
            'oversizedThresholds' => Craft::t('asset-monitor', 'Oversized thresholds'),
        ];
    }
}
