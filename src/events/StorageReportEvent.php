<?php

namespace Tahadudhiya\AssetMonitor\events;

use yii\base\Event;

/**
 * Lets other code add rows to the storage report: `$extra[] = ['label' => 'CDN cache', 'bytes' => 1234]`.
 */
class StorageReportEvent extends Event
{
    /** @var array<string, mixed> The report so far. */
    public array $report = [];

    /** @var list<array{label: string, bytes: int|null, note?: string}> */
    public array $extra = [];
}
