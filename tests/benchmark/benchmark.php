<?php

/**
 * Measures a full scan on synthetic libraries: N real assets (small files, every tenth one a
 * duplicate of another, every fifth related from an entry), in a temporary volume, inside a
 * transaction that is rolled back. Prints time, peak memory and database queries per size.
 *
 *     ddev exec -d /var/www/html/plugins/Asset-Monitor php tests/benchmark/benchmark.php 100 1000 10000
 *
 * Only the scan is measured, not creating the assets. Nothing is kept: the transaction is rolled
 * back and the temporary directory removed.
 */

require __DIR__ . '/../integration-bootstrap.php';

use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\ScanType;
use Tahadudhiya\AssetMonitor\Tests\_support\ProjectConfigSandbox;
use yii\base\Event;

$sizes = array_map('intval', array_slice($_SERVER['argv'] ?? [], 1)) ?: [100, 1000];
$plugin = AssetMonitor::getInstance() ?? exit("Asset Monitor isn't installed.\n");

foreach ($sizes as $size) {
    ProjectConfigSandbox::open();
    $transaction = Craft::$app->getDb()->beginTransaction();
    $root = sys_get_temp_dir() . '/am-bench-' . bin2hex(random_bytes(4));
    FileHelper::createDirectory($root);

    try {
        $fs = new Local(['name' => 'amBench', 'handle' => 'amBench' . $size, 'path' => $root, 'hasUrls' => true, 'url' => '/am-bench']);
        Craft::$app->getFs()->saveFilesystem($fs) || exit("Filesystem not saved\n");
        $volume = new Volume(['name' => 'amBench', 'handle' => 'amBench' . $size]);
        $volume->setFsHandle($fs->handle);
        Craft::$app->getVolumes()->saveVolume($volume) || exit("Volume not saved\n");
        $folderId = Craft::$app->getAssets()->getRootFolderByVolumeId((int)$volume->id)->id;
        $created = microtime(true);

        for ($i = 0; $i < $size; $i++) {
            $temp = tempnam(sys_get_temp_dir(), 'amb');
            file_put_contents($temp, $i % 10 === 0 ? 'duplicate body ' . intdiv($i, 20) : "body $i " . str_repeat('x', $i % 50));
            $asset = new Asset(['tempFilePath' => $temp, 'newFolderId' => $folderId, 'volumeId' => $volume->id, 'avoidFilenameConflicts' => true]);
            $asset->setFilename("bench-$i.txt");
            $asset->setScenario(Asset::SCENARIO_CREATE);
            Craft::$app->getElements()->saveElement($asset) || exit("Asset $i not saved\n");
        }

        $settings = $plugin->getSettings();
        $settings->volumes = [$volume->handle];
        $settings->scanTemplates = true;
        $settings->sourcePaths = ['@templates'];
        $settings->scanBatchSize = 200;
        $settings->contentBatchSize = 1000;

        foreach (array_keys(AssetMonitor::config()['components']) as $id) {
            $plugin->set($id, AssetMonitor::config()['components'][$id]);
        }

        $jobs = [];
        $catch = static function($event) use (&$jobs): void {
            $jobs[] = $event->job;
        };
        Event::on(\craft\queue\Queue::class, \craft\queue\Queue::EVENT_AFTER_PUSH, $catch);
        // Count every statement: Yii profiles each one when the connection's profiling is on.
        $counter = new class() extends \yii\log\Target {
            public int $queries = 0;

            public function collect($messages, $final): void
            {
                foreach ($messages as $message) {
                    if ($message[1] === \yii\log\Logger::LEVEL_PROFILE_BEGIN && str_starts_with((string)$message[2], 'yii\\db\\Command::')) {
                        $this->queries++;
                    }
                }
            }

            public function export(): void
            {
            }
        };
        $db = Craft::$app->getDb();
        $db->enableProfiling = true;
        Craft::getLogger()->dispatcher->targets['amBench'] = $counter;

        gc_collect_cycles();
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();
        $start = microtime(true);
        Craft::getLogger()->flush();
        $counter->queries = 0;
        $scan = $plugin->getScans()->start(ScanType::FULL);
        $ran = 0;

        while ($jobs !== []) {
            array_shift($jobs)->execute(Craft::$app->getQueue());
            $ran++;
        }

        $seconds = microtime(true) - $start;
        $peak = memory_get_peak_usage() - $memoryBefore;
        Craft::getLogger()->flush();
        $queries = $counter->queries;
        unset(Craft::getLogger()->dispatcher->targets['amBench']);
        $db->enableProfiling = false;
        Event::off(\craft\queue\Queue::class, \craft\queue\Queue::EVENT_AFTER_PUSH, $catch);
        $result = $plugin->getScans()->get($scan->id);

        printf(
            "%7d assets: scan %s in %.2f s (%.1f ms/asset), %d jobs, peak memory +%.1f MB, %s queries (creating them took %.1f s)\n",
            $size,
            $result->status->value,
            $seconds,
            $seconds / max(1, $size) * 1000,
            $ran,
            $peak / 1048576,
            number_format($queries),
            $start - $created,
        );
    } finally {
        $transaction->rollBack();
        ProjectConfigSandbox::close();
        FileHelper::removeDirectory($root);
    }
}
