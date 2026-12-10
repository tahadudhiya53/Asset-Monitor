<?php

namespace Tahadudhiya\AssetMonitor\events;

use Tahadudhiya\AssetMonitor\models\Scan;
use yii\base\Event;

/** A scan finished (completed, failed or was cancelled). */
class ScanEvent extends Event
{
    public Scan $scan;
}
