<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use GuzzleHttp\Client;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\detectors\BaseDetector;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\helpers\ReferenceExtractor;
use Tahadudhiya\AssetMonitor\helpers\SitemapParser;
use Tahadudhiya\AssetMonitor\helpers\UrlGuard;
use Tahadudhiya\AssetMonitor\helpers\UrlNormalizer;
use Tahadudhiya\AssetMonitor\models\Evidence;
use Tahadudhiya\AssetMonitor\models\Scan;
use Tahadudhiya\AssetMonitor\records\AssetRecord;
use Tahadudhiya\AssetMonitor\records\CrawlUrlRecord;
use yii\base\Component;

/**
 * The optional website crawl (off by default): fetches pages of the approved domains, reads the
 * asset URLs in their HTML and linked stylesheets, and records them as evidence.
 *
 * Only http(s) URLs on the approved domains are fetched, never with credentials; every address a
 * host resolves to is checked ({@see UrlGuard}) and the connection is pinned to those addresses,
 * so DNS can't be switched between the check and the request; redirects are not followed
 * automatically but checked like any other URL; responses are read up to a size limit; requests
 * are spaced out and time out. JavaScript is never run, and pages behind a login are not seen.
 */
class Crawler extends Component
{
    public const DETECTOR = 'frontend';

    private const STATUS_QUEUED = 'queued';
    private const STATUS_FETCHED = 'fetched';
    private const STATUS_FAILED = 'failed';
    private const STATUS_SKIPPED = 'skipped';

    /** Stylesheets read per crawl, at most. */
    private const MAX_STYLESHEETS = 50;

    /** @var callable(string): list<string>|null For tests: resolves host names. */
    public $resolver = null;

    /** @var \GuzzleHttp\HandlerStack|callable|null For tests: the HTTP handler. */
    public $httpHandler = null;

    private int $stylesheets = 0;

    /**
     * Fetches the next batch of pages. The first call queues the start URLs and sitemap pages.
     *
     * @return array{done: bool, total: int, fetched: int, failed: bool, warnings: list<string>}
     */
    public function batch(Scan $scan): array
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $warnings = [];

        if (!(new Query())->from(CrawlUrlRecord::TABLE)->where(['scanId' => $scan->id])->exists()) {
            $warnings = $this->seed($scan);
        }

        $rows = (new Query())
            ->from(CrawlUrlRecord::TABLE)
            ->where(['scanId' => $scan->id, 'status' => self::STATUS_QUEUED])
            ->orderBy(['depth' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($settings->crawlBatchSize)
            ->all();

        foreach ($rows as $row) {
            // Cancelled meanwhile: stop at once.
            $current = AssetMonitor::getInstance()->getScans()->get($scan->id);

            if ($current === null || !$current->status->isActive()) {
                break;
            }

            $warning = $this->fetchPage($scan, $row);

            if ($warning !== null) {
                $warnings[] = $warning;
            }

            if ($settings->crawlDelay > 0) {
                usleep($settings->crawlDelay * 1000);
            }
        }

        // Status => count.
        $statusCounts = array_map('intval', (new Query())->select(['status', 'n' => 'COUNT(*)'])->from(CrawlUrlRecord::TABLE)->where(['scanId' => $scan->id])->groupBy(['status'])->pairs());
        $fetched = $statusCounts[self::STATUS_FETCHED] ?? 0;
        $failed = $statusCounts[self::STATUS_FAILED] ?? 0;
        $total = array_sum($statusCounts);

        return [
            'done' => ($statusCounts[self::STATUS_QUEUED] ?? 0) === 0,
            'total' => $total,
            'fetched' => $fetched,
            // The crawl is reported failed when nothing could be fetched at all.
            'failed' => $fetched === 0 && $failed > 0,
            'warnings' => $warnings,
        ];
    }

    /**
     * After the crawl: evidence not seen again is removed. Assets whose evidence changed were
     * marked stale, so classification picks them up.
     */
    public function finish(Scan $scan): void
    {
        $fetched = (new Query())->from(CrawlUrlRecord::TABLE)->where(['scanId' => $scan->id, 'status' => self::STATUS_FETCHED])->exists();

        // A crawl that fetched nothing must not erase what earlier crawls found.
        if ($fetched) {
            AssetMonitor::getInstance()->getUsages()->prune(self::DETECTOR, Db::prepareDateForDb($scan->startedAt ?? new \DateTime()));
        }

        // Keep the last crawls' page lists only.
        $old = (new Query())->select(['scanId'])->distinct()->from(CrawlUrlRecord::TABLE)->where(['<', 'scanId', $scan->id - 5])->column();

        if ($old !== []) {
            Db::delete(CrawlUrlRecord::TABLE, ['scanId' => $old]);
        }
    }

    /**
     * @return list<string> Warnings.
     */
    private function seed(Scan $scan): array
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $warnings = [];
        $urls = $settings->frontendStartUrls;
        $sitemaps = $settings->frontendSitemaps;
        $seen = 0;

        while ($sitemaps !== [] && $seen < 10 && count($urls) < $settings->crawlMaxPages) {
            $sitemap = array_shift($sitemaps);
            $seen++;
            $response = $this->request($sitemap);

            if ($response['error'] !== null) {
                $warnings[] = Craft::t('asset-monitor', 'The sitemap {url} could not be read: {error}', ['url' => $sitemap, 'error' => $response['error']]);
                continue;
            }

            $parsed = SitemapParser::parse((string)$response['body'], $settings->crawlMaxPages);
            array_push($urls, ...$parsed['urls']);
            array_push($sitemaps, ...$parsed['sitemaps']);
        }

        foreach (array_slice(array_values(array_unique($urls)), 0, $settings->crawlMaxPages) as $url) {
            $this->enqueue($scan->id, $url, 0);
        }

        if ($urls === []) {
            $warnings[] = Craft::t('asset-monitor', 'The crawl has no pages to start from.');
        }

        return $warnings;
    }

    /**
     * A page URL normalised for fetching: like asset URLs, but a trailing slash is kept, since
     * `/about` and `/about/` can be different pages (and one often redirects to the other).
     */
    public static function pageUrl(string $url, ?string $base = null): ?string
    {
        $normalized = UrlNormalizer::normalize($url, $base);
        $path = (string)parse_url((string)preg_replace('/[?#].*$/s', '', trim($url)), PHP_URL_PATH);

        if ($normalized !== null && str_ends_with($path, '/') && !str_ends_with($normalized, '/')) {
            $normalized .= '/';
        }

        return $normalized;
    }

    private function enqueue(int $scanId, string $url, int $depth): void
    {
        $normalized = self::pageUrl($url);

        if ($normalized === null || !preg_match('#^https?://#i', $normalized)) {
            return;
        }

        $settings = AssetMonitor::getInstance()->getSettings();

        if ((int)(new Query())->from(CrawlUrlRecord::TABLE)->where(['scanId' => $scanId])->count() >= $settings->crawlMaxPages) {
            return;
        }

        try {
            Db::insert(CrawlUrlRecord::TABLE, [
                'scanId' => $scanId,
                'urlHash' => sha1($normalized),
                'url' => mb_substr($normalized, 0, 2000),
                'depth' => $depth,
                'status' => self::STATUS_QUEUED,
            ]);
        } catch (\yii\db\IntegrityException) {
            // Already queued.
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fetchPage(Scan $scan, array $row): ?string
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $url = (string)$row['url'];
        $response = $this->request($url);

        if ($response['redirect'] !== null) {
            $this->enqueue($scan->id, $response['redirect'], (int)$row['depth']);
            $this->mark((int)$row['id'], self::STATUS_SKIPPED, $response['status'], 'Redirect');

            return null;
        }

        if ($response['error'] !== null) {
            $this->mark((int)$row['id'], self::STATUS_FAILED, $response['status'], $response['error']);

            return Craft::t('asset-monitor', '{url} could not be fetched: {error}', ['url' => $url, 'error' => $response['error']]);
        }

        $body = (string)$response['body'];
        $this->mark((int)$row['id'], self::STATUS_FETCHED, $response['status'], null);

        if (!str_contains(strtolower((string)$response['type']), 'html')) {
            return null;
        }

        $references = [];

        foreach (ReferenceExtractor::urls($body, BaseDetector::assetExtensions()) as $found) {
            $references[] = $found['url'];
        }

        // Stylesheets on approved domains: their url() values too.
        if (preg_match_all('/<link\b[^>]*rel=["\']?stylesheet[^>]*>/i', $body, $links)) {
            foreach ($links[0] as $link) {
                if ($this->stylesheets >= self::MAX_STYLESHEETS || !preg_match('/href=["\']([^"\']+)["\']/i', $link, $href)) {
                    continue;
                }

                $cssUrl = UrlNormalizer::normalize($href[1], $url);

                if ($cssUrl === null) {
                    continue;
                }

                $this->stylesheets++;
                $css = $this->request($cssUrl);

                if ($css['error'] === null && $css['redirect'] === null) {
                    foreach (ReferenceExtractor::urls((string)$css['body']) as $found) {
                        $references[] = UrlNormalizer::normalize($found['url'], $cssUrl) ?? '';
                    }
                }
            }
        }

        $this->record($scan, $url, $references);

        // Links to more pages, one level deeper.
        if ((int)$row['depth'] < $settings->crawlDepth && preg_match_all('/<a\b[^>]*href=["\']([^"\'#]+)/i', $body, $anchors)) {
            foreach ($anchors[1] as $href) {
                $next = self::pageUrl($href, $url);

                if ($next !== null && UrlGuard::hostAllowed((string)UrlNormalizer::host($next), $settings->frontendDomains) && !preg_match('/\.(' . implode('|', array_map('preg_quote', BaseDetector::assetExtensions())) . ')$/i', $next)) {
                    $this->enqueue($scan->id, $next, (int)$row['depth'] + 1);
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $references
     */
    private function record(Scan $scan, string $pageUrl, array $references): void
    {
        $plugin = AssetMonitor::getInstance();
        $lookup = $plugin->getAssetLookup();
        $resolver = $lookup->resolver();
        $paths = [];

        foreach ($references as $reference) {
            $normalized = UrlNormalizer::normalize($reference, $pageUrl);
            $path = $normalized !== null ? $resolver->resolve($normalized) : null;

            if ($path !== null) {
                $paths[$lookup::pathKey($path)] = $path;
            }
        }

        if ($paths === []) {
            return;
        }

        $evidence = [];

        foreach ($lookup->byPaths(array_values($paths)) as $key => $ids) {
            foreach ($ids as $assetId) {
                $evidence[] = new Evidence(
                    assetId: $assetId,
                    sourceType: SourceType::FRONTEND,
                    detector: self::DETECTOR,
                    method: ($paths[$key]['transform'] ?? false) ? 'transform-url' : 'asset-url',
                    confidence: ($paths[$key]['anyExtension'] ?? false) && count($ids) > 1 ? Confidence::LOW : Confidence::MEDIUM,
                    location: mb_substr($pageUrl, 0, 500),
                );
            }
        }

        $plugin->getUsages()->recordAll($evidence, $scan->id);
        $assetIds = array_values(array_unique(array_map(static fn(Evidence $e): int => $e->assetId, $evidence)));

        foreach (array_chunk($assetIds, 500) as $chunk) {
            Db::update(AssetRecord::TABLE, ['stale' => true], ['assetId' => $chunk], [], false);
        }
    }

    private function mark(int $id, string $status, ?int $httpStatus, ?string $error): void
    {
        Db::update(CrawlUrlRecord::TABLE, ['status' => $status, 'httpStatus' => $httpStatus, 'error' => $error !== null ? mb_substr($error, 0, 255) : null], ['id' => $id]);
    }

    /**
     * One guarded request.
     *
     * @return array{status: int|null, type: string|null, body: string|null, redirect: string|null, error: string|null}
     */
    public function request(string $url): array
    {
        $settings = AssetMonitor::getInstance()->getSettings();
        $guard = new UrlGuard($settings->frontendDomains, $settings->crawlAllowPrivateNetwork, $this->resolver);
        $ips = [];
        $problem = $guard->problem($url, $ips);
        $result = ['status' => null, 'type' => null, 'body' => null, 'redirect' => null, 'error' => null];

        if ($problem !== null) {
            return ['error' => $problem] + $result;
        }

        $parts = parse_url($url);
        $port = (int)($parts['port'] ?? (strtolower((string)$parts['scheme']) === 'https' ? 443 : 80));
        $host = trim((string)$parts['host'], '[]');
        $options = [
            'allow_redirects' => false,
            'timeout' => $settings->crawlTimeout,
            'connect_timeout' => min(5, $settings->crawlTimeout),
            'http_errors' => false,
            'stream' => true,
            'headers' => ['User-Agent' => 'AssetMonitor/5 (Craft CMS; asset usage crawl)', 'Accept' => 'text/html,application/xhtml+xml,text/css,application/xml;q=0.9,*/*;q=0.1'],
        ];

        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            $options['curl'] = [CURLOPT_RESOLVE => array_map(static fn(string $ip): string => "$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip), $ips)];
        }

        if ($this->httpHandler !== null) {
            $options['handler'] = $this->httpHandler;
        }

        try {
            $client = $this->httpHandler !== null ? new Client(['handler' => $this->httpHandler]) : Craft::createGuzzleClient();
            $response = $client->request('GET', $url, $options);
        } catch (\Throwable $exception) {
            return ['error' => Inventory::safeMessage($exception)] + $result;
        }

        $status = $response->getStatusCode();
        $result['status'] = $status;
        $result['type'] = $response->getHeaderLine('Content-Type');

        if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
            $result['redirect'] = self::pageUrl($response->getHeaderLine('Location'), $url);

            return $result;
        }

        if ($status >= 400) {
            return ['error' => "HTTP $status"] + $result;
        }

        $body = $response->getBody();
        $content = '';

        while (!$body->eof() && strlen($content) < $settings->crawlMaxBytes) {
            $content .= $body->read(65536);
        }

        $body->close();
        $result['body'] = substr($content, 0, $settings->crawlMaxBytes);

        return $result;
    }
}
