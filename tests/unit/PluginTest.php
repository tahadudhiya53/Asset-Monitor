<?php

namespace Tahadudhiya\AssetMonitor\Tests\unit;

use PHPUnit\Framework\TestCase;
use Tahadudhiya\AssetMonitor\AssetMonitor;

/**
 * What Craft and the Plugin Store read from the plugin itself: metadata, files found by
 * convention, and a source message for every translated string.
 */
class PluginTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /**
     * @return array<string, mixed>
     */
    private static function composer(): array
    {
        return json_decode((string)file_get_contents(self::ROOT . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testComposerMetadataMatchesThePluginClass(): void
    {
        $composer = self::composer();

        self::assertSame('craft-plugin', $composer['type']);
        self::assertSame('tahadudhiya53/craft-asset-monitor', $composer['name']);
        self::assertSame(AssetMonitor::class, $composer['extra']['class']);
        self::assertSame('asset-monitor', $composer['extra']['handle']);
        self::assertSame('Asset Monitor', $composer['extra']['name']);
        self::assertSame('Taha Dudhiya', $composer['extra']['developer']);
        self::assertSame('^5.9.0', $composer['require']['craftcms/cms']);
        self::assertSame('>=8.2.0', $composer['require']['php']);
        // Nothing beyond Craft.
        self::assertSame(['php', 'craftcms/cms'], array_keys($composer['require']));
        self::assertSame('MIT', $composer['license']);
        self::assertStringStartsWith('# MIT License', (string)file_get_contents(self::ROOT . '/LICENSE.md'));
    }

    public function testTheVersionsAreTheOnesDevelopmentStaysOn(): void
    {
        $defaults = (new \ReflectionClass(AssetMonitor::class))->getDefaultProperties();

        self::assertSame('5.0.0', self::composer()['version']);
        self::assertSame('1.0.0', $defaults['schemaVersion']);
        self::assertTrue($defaults['hasCpSection']);
    }

    public function testThereIsOnlyTheInstallMigration(): void
    {
        self::assertSame(['Install.php'], array_map('basename', glob(self::ROOT . '/src/migrations/*.php') ?: []));
    }

    public function testBothIconsExistAndTheNavIconIsDrawnWithFills(): void
    {
        self::assertFileExists(self::ROOT . '/src/icon.svg');
        self::assertStringNotContainsString('stroke', (string)file_get_contents(self::ROOT . '/src/icon-mask.svg'));
    }

    public function testEveryTranslatedMessageHasASourceMessage(): void
    {
        $messages = require self::ROOT . '/src/translations/en/asset-monitor.php';
        $literal = "'((?:[^'\\\\]|\\\\.)*)'";
        $patterns = [
            'php' => ["/Craft::t\\(\\s*'asset-monitor',\\s*$literal/", "/Translation::prep\\(\\s*'asset-monitor',\\s*$literal/"],
            'twig' => ["/$literal\\|t\\('asset-monitor'/"],
            'js' => ["/\\bt\\($literal/"],
        ];
        $missing = [];
        $found = 0;
        $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/src')), '/\.(php|twig|js)$/');

        foreach ($files as $file) {
            $code = (string)file_get_contents((string)$file);

            foreach ($patterns[pathinfo((string)$file, PATHINFO_EXTENSION)] as $pattern) {
                preg_match_all($pattern, $code, $matches);

                foreach ($matches[1] as $message) {
                    // cp.js's own helper passes the category to Craft.t().
                    if ($message === 'asset-monitor') {
                        continue;
                    }

                    $found++;

                    if (!array_key_exists(stripslashes($message), $messages)) {
                        $missing[] = stripslashes($message);
                    }
                }
            }
        }

        self::assertGreaterThan(500, $found, 'The scan found too few messages to be reading the source.');
        self::assertSame([], array_values(array_unique($missing)));
    }

    public function testEveryPermissionIsUsedByAController(): void
    {
        $constants = array_filter((new \ReflectionClass(AssetMonitor::class))->getConstants(), static fn(string $name): bool => str_starts_with($name, 'PERMISSION_'), ARRAY_FILTER_USE_KEY);
        $controllers = implode('', array_map('file_get_contents', glob(self::ROOT . '/src/controllers/*.php') ?: []));

        foreach (array_keys($constants) as $name) {
            self::assertStringContainsString("AssetMonitor::$name", $controllers, "$name guards nothing.");
        }
    }

    public function testEveryControllerActionDeclaresItsPermission(): void
    {
        foreach (glob(self::ROOT . '/src/controllers/*Controller.php') ?: [] as $file) {
            $class = 'Tahadudhiya\\AssetMonitor\\controllers\\' . basename($file, '.php');

            if ((new \ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $permissions = (fn() => $this->permissions())->call($controller);

            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (preg_match('/^action([A-Z]\w*)$/', $method->name, $m) && $method->class === $class) {
                    $id = strtolower((string)preg_replace('/(?<!^)[A-Z]/', '-$0', $m[1]));
                    self::assertArrayHasKey($id, $permissions, "$class::{$method->name} has no permission.");
                }
            }
        }
    }
}
