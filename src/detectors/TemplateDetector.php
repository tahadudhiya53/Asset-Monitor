<?php

namespace Tahadudhiya\AssetMonitor\detectors;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\helpers\AssetQueryParser;
use Tahadudhiya\AssetMonitor\helpers\ReferenceExtractor;
use Tahadudhiya\AssetMonitor\helpers\UrlNormalizer;
use Tahadudhiya\AssetMonitor\models\DetectorBatch;
use Tahadudhiya\AssetMonitor\models\Evidence;
use Tahadudhiya\AssetMonitor\models\ScanContext;
use Tahadudhiya\AssetMonitor\records\UsageRecord;

/**
 * References in templates and source code (Twig, HTML, CSS, SCSS, JavaScript, TypeScript, JSON,
 * PHP…) under the configured directories. Files are read as text, never run.
 *
 * - Reference tags and asset URLs or paths that resolve through a volume's base URL: medium.
 * - Asset queries with literal values (`craft.assets().filename('logo.svg')`, `Asset::find()->id(4)`):
 *   high when they name an ID, a UID, or a file name in a named volume; medium for a file name alone.
 * - A file name of an asset written anywhere else, or a wildcard query: low, which makes the asset
 *   uncertain rather than used.
 * - Asset queries depending on runtime values: the volume they are limited to (or every volume)
 *   is reported as dynamic, which makes its assets uncertain unless that setting is off.
 *
 * Evidence names the file (relative to the project) and line, never its contents.
 */
class TemplateDetector extends BaseDetector
{
    public static function handle(): string
    {
        return 'templates';
    }

    public static function displayName(): string
    {
        return Craft::t('asset-monitor', 'Templates and source files');
    }

    public function isEnabled(): bool
    {
        return AssetMonitor::getInstance()->getSettings()->scanTemplates;
    }

    public function count(ScanContext $context): int
    {
        return count(AssetMonitor::getInstance()->getSourceFiles()->list()['files']);
    }

    public function detect(ScanContext $context, mixed $cursor, int $limit): DetectorBatch
    {
        $plugin = AssetMonitor::getInstance();
        $sources = $plugin->getSourceFiles();
        $list = $sources->list();
        $offset = (int)$cursor;
        $files = array_slice($list['files'], $offset, $limit);
        $warnings = [];
        $dynamic = [];
        $found = 0;

        if ($offset === 0 && $list['truncated']) {
            $warnings[] = Craft::t('asset-monitor', 'Only the first {count, number} source files were read.', ['count' => count($list['files'])]);
        }

        foreach ($files as $file) {
            [$count, $fileWarnings, $fileDynamic] = $this->readFile($file, $context);
            $found += $count;
            array_push($warnings, ...$fileWarnings);
            $dynamic += $fileDynamic;
        }

        $next = $offset + count($files);
        $done = $files === [] || $next >= count($list['files']);

        // Too many files to read them all: the detector can't complete.
        if ($done && $list['truncated']) {
            throw new \RuntimeException('There are more source files than can be read (' . count($list['files']) . '). Narrow the source directories.');
        }

        return new DetectorBatch($done ? null : $next, count($files), $found, $warnings, $dynamic, $done ? $sources->fingerprint() : null);
    }

    public function currentUses(Asset $asset): array
    {
        $count = (int)(new Query())
            ->from(UsageRecord::TABLE)
            ->where(['assetId' => $asset->id, 'detector' => self::handle()])
            ->andWhere(['not', ['confidence' => Confidence::LOW->value]])
            ->count();

        return $count > 0 ? [Craft::t('asset-monitor', 'Templates and source files: {count, number}', ['count' => $count])] : [];
    }

    /**
     * @return array{0: int, 1: list<string>, 2: array<string, string>}
     */
    private function readFile(string $file, ScanContext $context): array
    {
        $plugin = AssetMonitor::getInstance();
        $settings = $plugin->getSettings();
        $guard = $plugin->getSourceFiles()->guard();
        $relative = $guard->relative($file);
        $real = $guard->readableFile($file);

        if ($real === null) {
            return [0, [], []];
        }

        $size = (int)@filesize($real);

        if ($size > $settings->maxSourceFileSize) {
            return [0, [Craft::t('asset-monitor', '{file} was skipped: it is larger than the source file limit.', ['file' => $relative])], []];
        }

        $source = @file_get_contents($real);

        if ($source === false) {
            return [0, [Craft::t('asset-monitor', '{file} could not be read.', ['file' => $relative])], []];
        }

        $lookup = $plugin->getAssetLookup();
        $extensions = self::assetExtensions();
        $evidence = [];
        $dynamic = [];
        $warnings = [];
        $named = [];
        $add = function(array $ids, string $method, Confidence $confidence, int $line, ?string $context2 = null) use (&$evidence, &$named, $relative, $context): void {
            $volumes = AssetMonitor::getInstance()->getAssetLookup()->existing($ids);

            foreach ($volumes as $assetId => $volumeId) {
                if (!$context->covers($assetId, $volumeId)) {
                    continue;
                }

                $named[$assetId] = true;
                $evidence[] = new Evidence(
                    assetId: $assetId,
                    sourceType: SourceType::TEMPLATE,
                    detector: self::handle(),
                    method: $method,
                    confidence: $confidence,
                    location: "$relative:$line",
                    context: $context2,
                );
            }
        };

        foreach (ReferenceExtractor::referenceTags($source) as $tag) {
            $add([$tag['assetId']], 'reference-tag', Confidence::MEDIUM, $tag['line'], '{asset:' . $tag['assetId'] . '}');
        }

        // URLs and paths through each volume's base URL.
        $resolver = $context->resolver;
        $paths = [];

        if ($resolver->hasRoots()) {
            foreach (ReferenceExtractor::urls($source, $extensions) as $url) {
                $normalized = UrlNormalizer::normalize($url['url']);
                $path = $normalized !== null ? $resolver->resolve($normalized) : null;

                if ($path !== null) {
                    $paths[] = $path + ['line' => $url['line']];
                }
            }
        }

        if ($paths !== []) {
            $byPath = $lookup->byPaths($paths);

            foreach ($paths as $path) {
                $ids = $byPath[$lookup::pathKey($path)] ?? [];

                if ($ids === []) {
                    $plugin->getIssues()->recordUnresolved($lookup::describePath($path), "$relative:{$path['line']}", $context->scanId);
                    continue;
                }

                $add($ids, $path['transform'] ? 'transform-url' : 'asset-url', $path['anyExtension'] && count($ids) > 1 ? Confidence::LOW : Confidence::MEDIUM, $path['line']);
            }
        }

        // Asset queries.
        foreach (AssetQueryParser::parse($source) as $query) {
            if ($query['ids'] !== []) {
                $add($query['ids'], 'asset-query', Confidence::HIGH, $query['line'], $query['expression']);
            }

            if ($query['uids'] !== []) {
                $add($lookup->byUids($query['uids']), 'asset-query', Confidence::HIGH, $query['line'], $query['expression']);
            }

            if ($query['filenames'] !== []) {
                $matches = $lookup->byFilenames($query['filenames'], $query['volumes']);
                $ids = array_merge(...array_values($matches ?: [[]]));
                $add($ids, 'asset-query', $query['volumes'] !== [] ? Confidence::HIGH : Confidence::MEDIUM, $query['line'], $query['expression']);
            }

            foreach ($query['patterns'] as $pattern) {
                $add($lookup->byPattern($pattern, $query['volumes']), 'asset-query-pattern', Confidence::LOW, $query['line'], $query['expression']);
            }

            if ($query['dynamic']) {
                $where = "$relative:{$query['line']}";

                if ($query['volumes'] === []) {
                    $dynamic['*'] ??= $where;
                } else {
                    foreach ($query['volumes'] as $handle) {
                        $volume = Craft::$app->getVolumes()->getVolumeByHandle($handle);

                        if ($volume !== null) {
                            $dynamic[(string)$volume->id] ??= $where;
                        }
                    }
                }
            }
        }

        // File names written anywhere else (low confidence).
        $tokens = ReferenceExtractor::filenames($source, $extensions);

        if ($tokens !== []) {
            $lines = [];
            $names = [];

            foreach ($tokens as $token) {
                $lines[strtolower($token['filename'])] ??= $token['line'];
                $names[$token['filename']] = true;
            }

            foreach ($lookup->byFilenames(array_keys($names)) as $filename => $ids) {
                $ids = array_values(array_filter($ids, static fn(int $id): bool => !isset($named[$id])));

                if ($ids !== []) {
                    $add($ids, 'filename', Confidence::LOW, $lines[$filename], $filename);
                }
            }
        }

        return [$plugin->getUsages()->recordAll($evidence, $context->scanId), $warnings, $dynamic];
    }
}
