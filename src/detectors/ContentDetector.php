<?php

namespace Tahadudhiya\AssetMonitor\detectors;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\helpers\ReferenceExtractor;
use Tahadudhiya\AssetMonitor\helpers\UrlNormalizer;
use Tahadudhiya\AssetMonitor\models\DetectorBatch;
use Tahadudhiya\AssetMonitor\models\Evidence;
use Tahadudhiya\AssetMonitor\models\ScanContext;
use yii\db\Expression;

/**
 * References inside field content: rich text (CKEditor, Redactor and others), Markdown, plain
 * text, Link fields, tables and any other field that stores text. Craft 5 keeps every field value
 * in `elements_sites.content` as JSON, so one pass reads them all, including global sets, nested
 * entries, drafts and revisions.
 *
 * It finds Craft reference tags (`{asset:12:url}`, high confidence) and, unless turned off, URLs
 * and paths in `src`, `href`, `srcset`, `poster`, CSS `url()` and quoted paths that resolve to an
 * asset through its volume's base URL (medium confidence). Transform URLs resolve to the original.
 * Only rows that could hold one (a reference tag, or a volume's base path) are read. The content
 * itself is never stored: evidence keeps the field and the element.
 */
class ContentDetector extends BaseDetector implements ElementSourceDetectorInterface
{
    /** Asset scopes up to this size are read with a narrower query naming each asset. */
    private const NARROW_SCOPE = 100;

    public static function handle(): string
    {
        return 'content';
    }

    public static function displayName(): string
    {
        return Craft::t('asset-monitor', 'Field content');
    }

    public function isEnabled(): bool
    {
        return AssetMonitor::getInstance()->getSettings()->scanContent;
    }

    public function count(ScanContext $context): int
    {
        return (int)$this->query($context)->count();
    }

    public function detect(ScanContext $context, mixed $cursor, int $limit): DetectorBatch
    {
        $rows = $this->query($context)
            ->select(['elements_sites.id', 'elements_sites.elementId', 'elements_sites.siteId', 'content' => $this->contentText()])
            ->andWhere(['>', 'elements_sites.id', (int)$cursor])
            ->orderBy(['elements_sites.id' => SORT_ASC])
            ->limit($limit)
            ->all();

        [$found, $warnings] = $this->read($rows, $context);

        return new DetectorBatch($rows === [] ? null : (int)end($rows)['id'], count($rows), $found, $warnings);
    }

    public function detectForElements(array $elementIds, ScanContext $context): array
    {
        $assetIds = [];

        foreach (array_chunk($elementIds, 200) as $chunk) {
            $rows = (new Query())
                ->select(['elements_sites.id', 'elements_sites.elementId', 'elements_sites.siteId', 'content' => $this->contentText()])
                ->from(['elements_sites' => Table::ELEMENTS_SITES])
                ->where(['elements_sites.elementId' => $chunk])
                ->andWhere(['not', ['elements_sites.content' => null]])
                ->all();
            [, , $found] = $this->read($rows, $context, true);
            array_push($assetIds, ...$found);
        }

        return array_values(array_unique($assetIds));
    }

    public function currentUses(Asset $asset): array
    {
        $patterns = [];

        foreach ([':', '}', '@', '|'] as $next) {
            $patterns[] = '{asset:' . $asset->id . $next;
        }

        // The same tags stored URL-encoded by an editor or purifier.
        foreach (['%3A', '%7D', '%40', '%7C', '%7d', '%7c'] as $next) {
            $patterns[] = '%7Basset%3A' . $asset->id . $next;
            $patterns[] = '%7basset%3a' . $asset->id . $next;
        }

        if (AssetMonitor::getInstance()->getSettings()->scanContentUrls) {
            foreach (AssetMonitor::getInstance()->getAssetLookup()->resolver()->pathPrefixes((int)$asset->volumeId) as $prefix) {
                $path = $prefix . $asset->folderPath . $asset->getFilename();
                $patterns[] = $path;
                $patterns[] = str_replace('/', '\\/', $path);
                $patterns[] = $prefix . $asset->folderPath . rawurlencode($asset->getFilename());
            }
        }

        $condition = ['or'];

        foreach (array_unique($patterns) as $pattern) {
            $condition[] = ['like', $this->contentText(), $pattern];
        }

        $elementIds = array_map('intval', (new Query())
            ->select(['elementId'])
            ->distinct()
            ->from(['elements_sites' => Table::ELEMENTS_SITES])
            ->where($condition)
            ->limit(1000)
            ->column());

        return self::useLabels(Craft::t('asset-monitor', 'Field content'), self::countStates($elementIds));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{0: int, 1: list<string>, 2: list<int>} Evidence recorded, warnings, asset IDs found.
     */
    private function read(array $rows, ScanContext $context, bool $anyScope = false): array
    {
        if ($rows === []) {
            return [0, [], []];
        }

        $plugin = AssetMonitor::getInstance();
        $lookup = $plugin->getAssetLookup();
        $resolver = $context->resolver;
        $readUrls = $plugin->getSettings()->scanContentUrls && $resolver->hasRoots();
        $extensions = self::assetExtensions();
        $hits = [];
        $tagIds = [];
        $paths = [];

        foreach ($rows as $row) {
            $content = (string)$row['content'];
            $data = json_decode($content, true);
            $fields = is_array($data) ? $data : ['' => $content];

            foreach ($fields as $fieldKey => $value) {
                $texts = is_string($value) ? [$value] : (is_array($value) ? ReferenceExtractor::texts((string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) : []);

                foreach ($texts as $text) {
                    foreach (ReferenceExtractor::referenceTags($text) as $tag) {
                        $hits[] = ['row' => $row, 'field' => (string)$fieldKey, 'assetId' => $tag['assetId'], 'method' => 'reference-tag'];
                        $tagIds[] = $tag['assetId'];
                    }

                    if (!$readUrls) {
                        continue;
                    }

                    foreach (ReferenceExtractor::urls($text, $extensions) as $url) {
                        $normalized = UrlNormalizer::normalize($url['url']);
                        $path = $normalized !== null ? $resolver->resolve($normalized) : null;

                        if ($path !== null) {
                            $key = $lookup::pathKey($path);
                            $paths[$key] = $path;
                            $hits[] = ['row' => $row, 'field' => (string)$fieldKey, 'pathKey' => $key, 'method' => $path['transform'] ? 'transform-url' : 'asset-url', 'anyExtension' => $path['anyExtension']];
                        }
                    }
                }
            }
        }

        $existing = $lookup->existing($tagIds);
        $byPath = $lookup->byPaths(array_values($paths));
        $pathVolumes = $lookup->existing(array_merge(...array_values($byPath ?: [[]])));
        $states = $plugin->getElementStates()->resolve(array_map(static fn(array $hit): int => (int)$hit['row']['elementId'], $hits));
        $fieldMap = $plugin->getFieldMap();
        $issues = $plugin->getIssues();
        $evidence = [];
        $warnings = [];
        $found = [];

        foreach ($hits as $hit) {
            $elementId = (int)$hit['row']['elementId'];
            $field = $hit['field'] !== '' ? $fieldMap->forLayoutElement($hit['field']) : null;
            $state = $states[$elementId] ?? null;
            $where = $field !== null ? "element $elementId, {$field['name']}" : "element $elementId";

            if ($state === null) {
                continue;
            }

            if (isset($hit['assetId'])) {
                $ids = isset($existing[$hit['assetId']]) ? [$hit['assetId']] : [];
                $confidence = Confidence::HIGH;

                if ($ids === []) {
                    $issues->recordUnresolved("{asset:{$hit['assetId']}}", $where, $context->scanId);
                    continue;
                }
            } else {
                $ids = $byPath[$hit['pathKey']] ?? [];
                $confidence = $hit['anyExtension'] && count($ids) > 1 ? Confidence::LOW : Confidence::MEDIUM;

                if ($ids === []) {
                    $issues->recordUnresolved($lookup::describePath($paths[$hit['pathKey']]), $where, $context->scanId);
                    continue;
                }
            }

            foreach ($ids as $assetId) {
                $volumeId = $existing[$assetId] ?? $pathVolumes[$assetId] ?? null;

                if ($volumeId === null || (!$anyScope && !$context->covers($assetId, $volumeId))) {
                    continue;
                }

                $found[] = $assetId;
                $evidence[] = new Evidence(
                    assetId: $assetId,
                    sourceType: SourceType::CONTENT,
                    detector: self::handle(),
                    method: $hit['method'],
                    confidence: $confidence,
                    sourceState: $state['state'],
                    sourceElementId: $elementId,
                    rootElementId: $state['rootId'],
                    sourceSiteId: (int)$hit['row']['siteId'],
                    fieldId: $field['id'] ?? null,
                    fieldHandle: $field['handle'] ?? null,
                    fieldName: $field['name'] ?? null,
                    context: self::methodLabel($hit['method']),
                );
            }
        }

        return [$plugin->getUsages()->recordAll($evidence, $context->scanId), $warnings, array_values(array_unique($found))];
    }

    public static function methodLabel(string $method): string
    {
        return match ($method) {
            'reference-tag' => Craft::t('asset-monitor', 'Reference tag'),
            'asset-url' => Craft::t('asset-monitor', 'Asset URL'),
            'transform-url' => Craft::t('asset-monitor', 'Transform URL'),
            default => $method,
        };
    }

    /**
     * Content rows that could hold a reference: a reference tag or a volume's base path. A small
     * asset scope narrows it to rows naming those assets.
     */
    private function query(ScanContext $context): Query
    {
        $text = $this->contentText();
        $query = (new Query())
            ->from(['elements_sites' => Table::ELEMENTS_SITES])
            ->where(['not', ['elements_sites.content' => null]]);
        $patterns = [];

        if ($context->assetIds !== null && count($context->assetIds) <= self::NARROW_SCOPE) {
            $assets = (new Query())
                ->select(['assets.id', 'assets.filename', 'assets.volumeId', 'path' => 'folders.path'])
                ->from(['assets' => Table::ASSETS])
                ->leftJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
                ->where(['assets.id' => $context->assetIds])
                ->all();

            foreach ($assets as $asset) {
                $patterns[] = '{asset:' . $asset['id'];
                $patterns[] = '%7Basset%3A' . $asset['id'];
                $patterns[] = '%7basset%3a' . $asset['id'];

                if (AssetMonitor::getInstance()->getSettings()->scanContentUrls) {
                    $patterns[] = (string)$asset['filename'];
                    $patterns[] = rawurlencode((string)$asset['filename']);
                }
            }

            if ($patterns === []) {
                return $query->andWhere('0=1');
            }
        } else {
            $patterns[] = '{asset:';
            $patterns[] = '%7Basset';
            $patterns[] = '%7basset';

            if (AssetMonitor::getInstance()->getSettings()->scanContentUrls) {
                foreach ($context->resolver->pathPrefixes() as $prefix) {
                    $patterns[] = $prefix;
                    $patterns[] = str_replace('/', '\\/', $prefix);
                }
            }
        }

        $condition = ['or'];

        foreach (array_unique($patterns) as $pattern) {
            $condition[] = ['like', $text, $pattern];
        }

        return $query->andWhere($condition);
    }

    /** The content column as text: PostgreSQL won't match a pattern against JSON directly. */
    private function contentText(): Expression
    {
        return new Expression(Craft::$app->getDb()->getIsPgsql() ? 'CAST([[elements_sites.content]] AS TEXT)' : '[[elements_sites.content]]');
    }
}
