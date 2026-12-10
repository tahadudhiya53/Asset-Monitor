# Extending Asset Monitor

## A usage detector

Implement `UsageDetectorInterface` (or extend `BaseDetector`) and register it:

```php
use Tahadudhiya\AssetMonitor\detectors\BaseDetector;
use Tahadudhiya\AssetMonitor\enums\Confidence;
use Tahadudhiya\AssetMonitor\enums\SourceType;
use Tahadudhiya\AssetMonitor\events\RegisterDetectorsEvent;
use Tahadudhiya\AssetMonitor\models\DetectorBatch;
use Tahadudhiya\AssetMonitor\models\Evidence;
use Tahadudhiya\AssetMonitor\models\ScanContext;
use Tahadudhiya\AssetMonitor\services\Detection;
use yii\base\Event;

class NewsletterDetector extends BaseDetector
{
    public static function handle(): string { return 'newsletter'; }
    public static function displayName(): string { return 'Newsletter archive'; }

    public function count(ScanContext $context): int { return MyNewsletters::count(); }

    public function detect(ScanContext $context, mixed $cursor, int $limit): DetectorBatch
    {
        $rows = MyNewsletters::after((int)$cursor, $limit);   // your own storage

        foreach ($rows as $row) {
            foreach ($row->assetIds as $assetId) {
                AssetMonitor::getInstance()->getUsages()->record(new Evidence(
                    assetId: $assetId,
                    sourceType: SourceType::CUSTOM,
                    detector: self::handle(),
                    method: 'newsletter',
                    confidence: Confidence::HIGH,
                    location: 'Newsletter ' . $row->id,
                ), $context->scanId);
            }
        }

        return new DetectorBatch($rows ? end($rows)->id : null, count($rows));
    }

    public function currentUses(\craft\elements\Asset $asset): array
    {
        return MyNewsletters::uses($asset->id) ? ['Newsletter archive'] : [];
    }
}

Event::on(Detection::class, Detection::EVENT_REGISTER_DETECTORS, function(RegisterDetectorsEvent $event) {
    $event->detectors[] = NewsletterDetector::class;
});
```

Rules: return a batch with a `null` cursor when done; throw on failure (the scan retries, then
marks the detector failed and its assets uncertain); keep `isRequired()` true unless use found by
the detector is optional; never write to assets, files or content; never store content in evidence.

## Protecting assets by your own rules

```php
use Tahadudhiya\AssetMonitor\events\ProtectionCheckEvent;
use Tahadudhiya\AssetMonitor\services\Protection;

Event::on(Protection::class, Protection::EVENT_CHECK_PROTECTION, function(ProtectionCheckEvent $event) {
    if (MyApp::usesAsset($event->asset->uid)) {
        $event->protection = 'Used by the mobile app';
    }
});
```

Checked live before every cleanup and on the asset page.

## Extra storage report rows

```php
use Tahadudhiya\AssetMonitor\events\StorageReportEvent;
use Tahadudhiya\AssetMonitor\services\Storage;

Event::on(Storage::class, Storage::EVENT_DEFINE_REPORT, function(StorageReportEvent $event) {
    $event->extra[] = ['label' => 'CDN cache', 'bytes' => MyCdn::bytes(), 'note' => 'From the CDN API'];
});
```

## Reacting to scans and cleanups

```php
use Tahadudhiya\AssetMonitor\events\CleanupEvent;
use Tahadudhiya\AssetMonitor\events\ScanEvent;
use Tahadudhiya\AssetMonitor\services\RecycleBin;
use Tahadudhiya\AssetMonitor\services\Scans;

Event::on(Scans::class, Scans::EVENT_AFTER_SCAN, fn(ScanEvent $e) => Craft::info("Scan {$e->scan->id}: {$e->scan->status->value}"));
Event::on(RecycleBin::class, RecycleBin::EVENT_AFTER_ACTION, fn(CleanupEvent $e) => Craft::info("$e->action asset $e->assetId ($e->bytes bytes)"));
```

## GraphQL and MCP

Not provided. Destructive operations are not exposed outside the control panel and console.
