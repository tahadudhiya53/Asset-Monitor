<?php

namespace Tahadudhiya\AssetMonitor\Tests\unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\enums\FileStatus;
use Tahadudhiya\AssetMonitor\enums\ProtectionType;
use Tahadudhiya\AssetMonitor\helpers\CsvCell;
use Tahadudhiya\AssetMonitor\helpers\Duplicates;
use Tahadudhiya\AssetMonitor\helpers\PathGuard;
use Tahadudhiya\AssetMonitor\helpers\ProtectionMatcher;
use Tahadudhiya\AssetMonitor\helpers\Size;
use Tahadudhiya\AssetMonitor\helpers\UrlGuard;
use Tahadudhiya\AssetMonitor\services\Exports;
use Tahadudhiya\AssetMonitor\services\Inventory;
use Tahadudhiya\AssetMonitor\services\Schedule;

/**
 * The guards: CSV injection, paths, SSRF, protection rules, duplicates, sizes, schedules.
 */
class SafetyTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function cells(): iterable
    {
        yield 'formula' => ['=SUM(A1)', "'=SUM(A1)"];
        yield 'plus' => ['+1', "'+1"];
        yield 'minus' => ['-cmd', "'-cmd"];
        yield 'at' => ['@HYPERLINK("x")', "'@HYPERLINK(\"x\")"];
        yield 'tab' => ["\t=1", "'\t=1"];
        yield 'leading space then formula' => [' =1', "' =1"];
        yield 'full-width equals' => ['＝1', "'＝1"];
        yield 'plain' => ['photo.jpg', 'photo.jpg'];
        yield 'negative number stays a number' => [-5, '-5'];
        yield 'bool' => [true, 'Yes'];
        yield 'null' => [null, ''];
        yield 'control characters removed' => ["a\x00b\x07c", 'abc'];
    }

    #[DataProvider('cells')]
    public function testCsvCellsCantBeFormulas(mixed $value, string $expected): void
    {
        self::assertSame($expected, CsvCell::escape($value));
    }

    public function testPathGuard(): void
    {
        $root = sys_get_temp_dir() . '/am-guard-' . bin2hex(random_bytes(4));
        mkdir("$root/templates/sub", 0777, true);
        mkdir("$root/vendor", 0777, true);
        mkdir("$root/outside-link-target", 0777, true);
        file_put_contents("$root/templates/a.twig", 'x');
        file_put_contents("$root/templates/.env", 'SECRET=1');
        $outside = sys_get_temp_dir() . '/am-guard-outside-' . bin2hex(random_bytes(4));
        mkdir($outside);
        @symlink($outside, "$root/templates/escape");

        $guard = new PathGuard("$root/templates", ['sub']);

        try {
            self::assertNotNull($guard->resolveDirectory("$root/templates"));
            self::assertNull($guard->resolveDirectory("$root/templates/../vendor"), 'Parent directories are outside the root.');
            self::assertNull($guard->resolveDirectory('/etc'));
            self::assertNull($guard->resolveDirectory("$root/templates/escape"), 'A symlink out of the root is not followed.');
            self::assertNull($guard->resolveDirectory("bad\0path"));
            self::assertNotNull($guard->readableFile("$root/templates/a.twig"));
            self::assertNull($guard->readableFile("$root/templates/.env"), 'Environment files are never read.');
            self::assertTrue($guard->isExcludedDirectory("$root/templates/sub"));
            self::assertTrue($guard->isExcludedDirectory("$root/templates/node_modules"));
            self::assertTrue($guard->isExcludedDirectory("$root/templates/.git"));
            self::assertSame('a.twig', $guard->relative(realpath("$root/templates/a.twig")));
            self::assertTrue(PathGuard::isExcludedFile('license.key'));
            self::assertTrue(PathGuard::isExcludedFile('db-backup.sql'));
            self::assertFalse(PathGuard::isExcludedFile('header.twig'));
        } finally {
            @unlink("$root/templates/escape");
            @unlink("$root/templates/a.twig");
            @unlink("$root/templates/.env");
            @rmdir("$root/templates/sub");
            @rmdir("$root/templates");
            @rmdir("$root/vendor");
            @rmdir("$root/outside-link-target");
            @rmdir($root);
            @rmdir($outside);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function relativePaths(): iterable
    {
        yield 'plain' => ['2026/01/a.jpg', true];
        yield 'parent' => ['../a.jpg', false];
        yield 'nested parent' => ['a/../../b', false];
        yield 'absolute' => ['/etc/passwd', false];
        yield 'windows drive' => ['C:\\a', false];
        yield 'backslash parent' => ['a\\..\\b', false];
        yield 'nul' => ["a\0b", false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('relativePaths')]
    public function testSafeRelativePaths(string $path, bool $safe): void
    {
        self::assertSame($safe, PathGuard::isSafeRelativePath($path));
    }

    /**
     * @return iterable<string, array{string, list<string>, bool, list<string>, bool}>
     */
    public static function crawlUrls(): iterable
    {
        $public = ['93.184.216.34'];
        yield 'approved public host' => ['https://www.example.com/a', ['www.example.com'], false, $public, true];
        yield 'other host' => ['https://evil.example.net/', ['www.example.com'], false, $public, false];
        yield 'subdomain is not the domain' => ['https://a.www.example.com/', ['www.example.com'], false, $public, false];
        yield 'ftp' => ['ftp://www.example.com/', ['www.example.com'], false, $public, false];
        yield 'credentials' => ['https://user:pass@www.example.com/', ['www.example.com'], false, $public, false];
        yield 'resolves to loopback' => ['https://www.example.com/', ['www.example.com'], false, ['127.0.0.1'], false];
        yield 'resolves to private' => ['https://www.example.com/', ['www.example.com'], false, ['10.0.0.5'], false];
        yield 'one private address among public' => ['https://www.example.com/', ['www.example.com'], false, ['93.184.216.34', '192.168.1.1'], false];
        yield 'private allowed by config' => ['https://site.ddev.site/', ['site.ddev.site'], true, ['127.0.0.1'], true];
        yield 'metadata never, even with private allowed' => ['http://169.254.169.254/latest', ['169.254.169.254'], true, [], false];
        yield 'metadata by DNS' => ['https://www.example.com/', ['www.example.com'], true, ['169.254.169.254'], false];
        yield 'ipv6 loopback' => ['https://[::1]/', ['::1'], false, [], false];
        yield 'unresolvable' => ['https://www.example.com/', ['www.example.com'], false, [], false];
        yield 'port must match' => ['https://www.example.com:8443/', ['www.example.com'], false, $public, false];
        yield 'explicit port approved' => ['https://www.example.com:8443/', ['www.example.com:8443'], false, $public, true];
    }

    /**
     * @param list<string> $domains
     * @param list<string> $ips
     */
    #[DataProvider('crawlUrls')]
    public function testTheCrawlCantReachWhereItShouldnt(string $url, array $domains, bool $allowPrivate, array $ips, bool $allowed): void
    {
        $guard = new UrlGuard($domains, $allowPrivate, static fn(string $host): array => $ips);

        self::assertSame($allowed, $guard->problem($url) === null);
    }

    public function testProtectionRules(): void
    {
        $now = new DateTimeImmutable();
        $asset = ['id' => 7, 'volumeId' => 2, 'volumeHandle' => 'brand', 'folderPath' => 'logos/2024/', 'filename' => 'Logo-Dark.SVG'];

        self::assertTrue(ProtectionMatcher::matches(['type' => 'asset', 'assetId' => 7], $asset, $now));
        self::assertFalse(ProtectionMatcher::matches(['type' => 'asset', 'assetId' => 8], $asset, $now));
        self::assertTrue(ProtectionMatcher::matches(['type' => 'volume', 'volumeId' => 2], $asset, $now));
        self::assertTrue(ProtectionMatcher::matches(['type' => 'folder', 'volumeId' => 2, 'pattern' => 'logos/'], $asset, $now), 'Subfolders are covered.');
        self::assertFalse(ProtectionMatcher::matches(['type' => 'folder', 'volumeId' => 2, 'pattern' => 'log/'], $asset, $now));
        self::assertTrue(ProtectionMatcher::matches(['type' => 'filename', 'pattern' => 'logo-*.svg'], $asset, $now), 'Case-insensitive.');
        self::assertFalse(ProtectionMatcher::matches(['type' => 'filename', 'pattern' => 'logo-?.svg'], $asset, $now));
        self::assertTrue(ProtectionMatcher::matches(['type' => 'path', 'pattern' => 'brand/logos/**'], $asset, $now));
        self::assertFalse(ProtectionMatcher::matches(['type' => 'path', 'pattern' => 'brand/logos/*'], $asset, $now), '* stops at a slash.');
        self::assertTrue(ProtectionMatcher::matches(['type' => 'extension', 'pattern' => 'pdf, .svg'], $asset, $now));
        self::assertFalse(ProtectionMatcher::matches(['type' => 'volume', 'volumeId' => 2, 'enabled' => false], $asset, $now), 'A rule turned off.');
        self::assertFalse(ProtectionMatcher::matches(['type' => 'volume', 'volumeId' => 2, 'expiresAt' => $now->modify('-1 day')], $asset, $now), 'An expired rule.');
        self::assertTrue(ProtectionMatcher::matches(['type' => 'volume', 'volumeId' => 2, 'expiresAt' => $now->modify('+1 day')], $asset, $now));
        self::assertFalse(ProtectionMatcher::matches(['type' => 'filename', 'pattern' => ''], $asset, $now), 'An empty pattern matches nothing.');
        self::assertTrue(ProtectionMatcher::validPattern(ProtectionType::EXTENSION, 'pdf, docx'));
        self::assertFalse(ProtectionMatcher::validPattern(ProtectionType::EXTENSION, 'p*f'));
        self::assertFalse(ProtectionMatcher::validPattern(ProtectionType::FILENAME, 'a/b.jpg'));
    }

    public function testDuplicateGroupingAndPrimary(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);

        self::assertSame([$a => [1, 3]], Duplicates::group([1 => $a, 2 => $b, 3 => $a, 4 => null, 5 => 'not-a-hash']));
        self::assertSame(2000, Duplicates::savings(3, 1000));
        self::assertSame(0, Duplicates::savings(1, 1000));

        $members = [
            ['assetId' => 1, 'usageCount' => 5, 'isProtected' => false, 'dateCreated' => '2020-01-01'],
            ['assetId' => 2, 'usageCount' => 1, 'isProtected' => true, 'dateCreated' => '2024-01-01'],
            ['assetId' => 3, 'usageCount' => 9, 'isProtected' => false, 'dateCreated' => '2021-01-01'],
        ];
        self::assertSame(2, Duplicates::primary($members), 'A protected copy is kept first.');
        unset($members[1]);
        self::assertSame(3, Duplicates::primary(array_values($members)), 'Then the most used.');
        self::assertSame(1, Duplicates::primary([['assetId' => 4, 'usageCount' => 0, 'isProtected' => false, 'dateCreated' => '2022-01-01'], ['assetId' => 1, 'usageCount' => 0, 'isProtected' => false, 'dateCreated' => '2020-01-01']]), 'Then the oldest.');

        self::assertTrue(Duplicates::hashValid($a, 10, 100, 10, 100));
        self::assertFalse(Duplicates::hashValid($a, 10, 100, 11, 100), 'Size changed.');
        self::assertFalse(Duplicates::hashValid($a, 10, 100, 10, 101), 'File date changed.');
        self::assertFalse(Duplicates::hashValid(null, 10, 100, 10, 100));
    }

    public function testSizes(): void
    {
        self::assertSame('0 B', Size::format(0));
        self::assertSame('1.0 KB', Size::format(1024));
        self::assertSame('1.5 MB', Size::format(1572864));
        self::assertSame('—', Size::format(null));
        self::assertSame('image', Size::group('image'));
        self::assertSame('document', Size::group('pdf'));
        self::assertSame('archive', Size::group('compressed'));
        self::assertSame('other', Size::group('unknown'));
        self::assertSame(25.0, Size::percent(1, 4));
        self::assertSame(0.0, Size::percent(1, 0));
    }

    public function testStorageErrorsAreSortedWithoutGuessingMissing(): void
    {
        self::assertSame(FileStatus::PERMISSION, Inventory::classifyError(new \RuntimeException('403 Forbidden')));
        self::assertSame(FileStatus::PERMISSION, Inventory::classifyError(new \RuntimeException('Access Denied')));
        self::assertSame(FileStatus::TEMPORARY, Inventory::classifyError(new \RuntimeException('cURL error 28: Operation timed out')));
        self::assertSame(FileStatus::REMOTE_ERROR, Inventory::classifyError(new \RuntimeException('Something odd')));
        self::assertSame(FileStatus::UNKNOWN, Inventory::classifyError(null));
        self::assertStringNotContainsString('Signature', Inventory::safeMessage(new \RuntimeException('Failed https://bucket.s3.amazonaws.com/a.jpg?X-Amz-Signature=abc')));
        self::assertStringNotContainsString('secret', Inventory::safeMessage(new \RuntimeException('Failed https://key:secret@host/a')));
    }

    public function testZipNamesAreUnique(): void
    {
        $names = [];

        self::assertSame('v/a.jpg', Exports::uniqueName('v/a.jpg', $names));
        self::assertSame('v/a (2).jpg', Exports::uniqueName('v/a.jpg', $names));
        self::assertSame('v/A (3).jpg', Exports::uniqueName('v/A.jpg', $names), 'Case is kept; names differing only in case still count as taken.');
    }

    public function testSchedule(): void
    {
        $now = new DateTimeImmutable('2026-06-10 02:30:00');

        self::assertTrue(Schedule::isDue('daily', 1, 5, null, $now));
        self::assertFalse(Schedule::isDue('daily', 1, 5, $now->modify('-2 hours'), $now));
        self::assertTrue(Schedule::isDue('daily', 1, 5, $now->modify('-21 hours'), $now));
        self::assertFalse(Schedule::isDue('daily', 3, 5, null, $now), 'Outside the window.');
        self::assertTrue(Schedule::isDue('weekly', 22, 4, $now->modify('-7 days'), $now), 'A window past midnight.');
        self::assertFalse(Schedule::isDue('weekly', 1, 5, $now->modify('-3 days'), $now));
        self::assertFalse(Schedule::isDue('manual', 0, 23, null, $now));
        self::assertTrue(Schedule::isDue('monthly', 1, 5, $now->modify('-28 days'), $now));
    }
}
