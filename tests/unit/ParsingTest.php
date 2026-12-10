<?php

namespace Tahadudhiya\AssetMonitor\Tests\unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\helpers\AssetPathResolver;
use Tahadudhiya\AssetMonitor\helpers\AssetQueryParser;
use Tahadudhiya\AssetMonitor\helpers\ReferenceExtractor;
use Tahadudhiya\AssetMonitor\helpers\SitemapParser;
use Tahadudhiya\AssetMonitor\helpers\UrlNormalizer;

/**
 * Reading references out of content and source code: URLs, reference tags, asset queries.
 */
class ParsingTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null, string|null}>
     */
    public static function urls(): iterable
    {
        yield 'root-relative' => ['/uploads/a.jpg', null, '/uploads/a.jpg'];
        yield 'query and fragment' => ['/uploads/a.jpg?v=3#top', null, '/uploads/a.jpg'];
        yield 'encoded' => ['/uploads/my%20file.jpg', null, '/uploads/my file.jpg'];
        yield 'double encoded' => ['/uploads/my%2520file.jpg', null, '/uploads/my file.jpg'];
        yield 'encoded slash is not a separator' => ['/uploads/a%2Fb.jpg', null, '/uploads/ab.jpg'];
        yield 'dot segments' => ['/uploads/x/../a.jpg', null, '/uploads/a.jpg'];
        yield 'absolute, host case' => ['HTTPS://Example.COM/uploads/a.jpg', null, 'https://example.com/uploads/a.jpg'];
        yield 'default port dropped' => ['https://example.com:443/a.jpg', null, 'https://example.com/a.jpg'];
        yield 'protocol-relative' => ['//cdn.example.com/a.jpg', null, 'https://cdn.example.com/a.jpg'];
        yield 'relative to a page' => ['img/a.jpg', 'https://example.com/blog/post', 'https://example.com/blog/img/a.jpg'];
        yield 'root-relative to a page' => ['/a.jpg', 'https://example.com/blog/post', 'https://example.com/a.jpg'];
        yield 'html entities' => ['/uploads/a&amp;b.jpg', null, '/uploads/a&b.jpg'];
        yield 'data URI' => ['data:image/png;base64,AAA', null, null];
        yield 'mailto' => ['mailto:a@example.com', null, null];
        yield 'javascript' => ['javascript:alert(1)', null, null];
        yield 'twig expression' => ['{{ asset.url }}', null, null];
        yield 'empty' => ['  ', null, null];
    }

    #[DataProvider('urls')]
    public function testUrlNormalisation(string $url, ?string $base, ?string $expected): void
    {
        self::assertSame($expected, UrlNormalizer::normalize($url, $base));
    }

    public function testReferenceTags(): void
    {
        $found = ReferenceExtractor::referenceTags("<img src=\"{asset:12:url}\">\n{asset:34}\n{asset:56@2:url||/fallback.jpg} {asset:7|x} {asset:abc} {entry:9:url}");

        self::assertSame([12, 34, 56, 7], array_column($found, 'assetId'));
        self::assertSame([1, 2, 3, 3], array_column($found, 'line'));
    }

    public function testUrlEncodedReferenceTagsAreFound(): void
    {
        // As CKEditor's purifier can store them.
        $found = ReferenceExtractor::referenceTags('<img src="%7Basset%3A14%3Aurl%7D" alt=""><a href="%7basset%3a15%7d">x</a> 100%7B not a tag');

        self::assertSame([14, 15], array_column($found, 'assetId'));
    }

    public function testUrlsInHtmlCssAndScripts(): void
    {
        $html = <<<'HTML'
            <img src="/uploads/a.jpg" srcset="/uploads/a-400.jpg 400w, /uploads/a-800.jpg 800w" alt="">
            <video poster='/uploads/poster.png'><source src=/uploads/clip.mp4></video>
            <a href="/files/doc.pdf">Download</a>
            <div style="background-image: url('/uploads/bg.jpg')"></div>
            <div data-src="/uploads/lazy.webp"></div>
            HTML;
        $css = ".hero { background: url(\"/uploads/banner.jpg\") no-repeat; } @import 'theme.css';";
        $js = "const logo = '/uploads/logo.svg'; fetch(`/api/items`);";
        $json = '{"html":"<img src=\"/uploads/json.jpg\">"}';
        $markdown = "![Alt](/uploads/md.png \"Title\")";

        $urls = static fn(string $text): array => array_column(ReferenceExtractor::urls($text, ['jpg', 'png', 'svg', 'pdf', 'mp4', 'webp']), 'url');

        self::assertEqualsCanonicalizing(['/uploads/a.jpg', '/uploads/a-400.jpg', '/uploads/a-800.jpg', '/uploads/poster.png', '/uploads/clip.mp4', '/files/doc.pdf', '/uploads/bg.jpg', '/uploads/lazy.webp'], array_unique($urls($html)));
        self::assertContains('/uploads/banner.jpg', $urls($css));
        self::assertContains('theme.css', $urls($css));
        self::assertContains('/uploads/logo.svg', $urls($js));
        self::assertNotContains('/api/items', $urls($js));
        self::assertContains('/uploads/json.jpg', $urls($json));
        self::assertContains('/uploads/md.png', $urls($markdown));
    }

    public function testFilenames(): void
    {
        $names = array_column(ReferenceExtractor::filenames("{% set f = 'company-logo.svg' %} see report.final.pdf and not.anextension", ['svg', 'pdf']), 'filename');

        self::assertSame(['company-logo.svg', 'report.final.pdf'], $names);
    }

    public function testContentJsonTexts(): void
    {
        self::assertSame(['<p>a</p>', 'x'], ReferenceExtractor::texts('{"uid-1":"<p>a</p>","uid-2":{"nested":["x"]}}'));
        self::assertSame(['plain text'], ReferenceExtractor::texts('plain text'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function queries(): iterable
    {
        yield 'twig filename' => ["{% set logo = craft.assets()\n    .filename('company-logo.svg')\n    .one() %}", ['filenames' => ['company-logo.svg'], 'dynamic' => false, 'line' => 1]];
        yield 'twig property style' => ["{% set a = craft.assets.filename(\"x.jpg\").volume('images').one() %}", ['filenames' => ['x.jpg'], 'volumes' => ['images'], 'dynamic' => false]];
        yield 'criteria object' => ["{% set a = craft.assets({filename: 'a.png', volume: 'brand'}).one() %}", ['filenames' => ['a.png'], 'volumes' => ['brand'], 'dynamic' => false]];
        yield 'ids' => ["{% set a = craft.assets().id([12, 13]).all() %}", ['ids' => [12, 13], 'dynamic' => false]];
        yield 'php' => ["\$logo = Asset::find()->filename('logo.png')->one();", ['filenames' => ['logo.png'], 'dynamic' => false]];
        yield 'php fqcn' => ["\$a = \\craft\\elements\\Asset::find()->id(5)->one();", ['ids' => [5], 'dynamic' => false]];
        yield 'dynamic filename' => ["{% set a = craft.assets().volume('images').filename(entry.slug ~ '.jpg').one() %}", ['volumes' => ['images'], 'dynamic' => true]];
        yield 'dynamic id, no volume' => ["{% set a = craft.assets().id(someId).one() %}", ['volumes' => [], 'dynamic' => true]];
        yield 'whole volume' => ["{% for img in craft.assets().volume('gallery').all() %}", ['volumes' => ['gallery'], 'dynamic' => true]];
        yield 'interpolated string' => ["{% set a = craft.assets().filename(\"#{slug}.jpg\").one() %}", ['dynamic' => true]];
        yield 'related to' => ["{% set a = craft.assets().relatedTo(entry).all() %}", ['dynamic' => false]];
        yield 'wildcard' => ["{% set a = craft.assets().filename('hero-*').all() %}", ['patterns' => ['hero-*'], 'dynamic' => false]];
        yield 'criteria variable' => ["{% set a = craft.assets(criteria).all() %}", ['dynamic' => true]];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('queries')]
    public function testAssetQueries(string $source, array $expected): void
    {
        $queries = AssetQueryParser::parse($source);

        self::assertCount(1, $queries);

        foreach ($expected as $key => $value) {
            self::assertSame($value, $queries[0][$key], $key);
        }
    }

    public function testNoQueriesInPlainText(): void
    {
        self::assertSame([], AssetQueryParser::parse('Craft assets are files.'));
    }

    public function testPathResolution(): void
    {
        $resolver = new AssetPathResolver([1 => ['https://example.com/uploads/'], 2 => ['/media/docs']]);

        self::assertSame(['volumeId' => 1, 'folderPath' => 'photos/', 'filename' => 'a.jpg', 'transform' => false, 'anyExtension' => false], $resolver->resolve('https://example.com/uploads/photos/a.jpg'));
        // Absolute base URLs also match their root-relative form.
        self::assertSame(1, $resolver->resolve('/uploads/a.jpg')['volumeId'] ?? null);
        self::assertSame(['volumeId' => 2, 'folderPath' => '', 'filename' => 'f.pdf', 'transform' => false, 'anyExtension' => false], $resolver->resolve('/media/docs/f.pdf'));
        $transform = $resolver->resolve('/uploads/photos/_800x600_crop_center-center_82_none/a.webp');
        self::assertSame('photos/', $transform['folderPath']);
        self::assertTrue($transform['transform']);
        self::assertTrue($transform['anyExtension']);
        self::assertNull($resolver->resolve('/other/a.jpg'));
        self::assertNull($resolver->resolve('/uploads/'));
        self::assertEqualsCanonicalizing(['/uploads/', '/media/docs/'], $resolver->pathPrefixes());
    }

    public function testSitemaps(): void
    {
        $index = '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://example.com/s1.xml</loc></sitemap></sitemapindex>';
        $set = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.com/a</loc></url><url><loc>ftp://x</loc></url></urlset>';
        $xxe = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><urlset><url><loc>&e;</loc></url></urlset>';

        self::assertSame(['https://example.com/s1.xml'], SitemapParser::parse($index)['sitemaps']);
        self::assertSame(['https://example.com/a'], SitemapParser::parse($set)['urls']);
        self::assertSame(['urls' => [], 'sitemaps' => []], SitemapParser::parse($xxe));
        self::assertSame(['urls' => [], 'sitemaps' => []], SitemapParser::parse('not xml'));
    }
}
