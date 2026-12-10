<?php

namespace Tahadudhiya\AssetMonitor\events;

use Tahadudhiya\AssetMonitor\detectors\UsageDetectorInterface;
use yii\base\Event;

/**
 * Lets other plugins and modules add usage detectors:
 *
 * ```php
 * Event::on(Detection::class, Detection::EVENT_REGISTER_DETECTORS, function(RegisterDetectorsEvent $event) {
 *     $event->detectors[] = MyDetector::class;
 * });
 * ```
 */
class RegisterDetectorsEvent extends Event
{
    /** @var list<class-string<UsageDetectorInterface>|UsageDetectorInterface> */
    public array $detectors = [];
}
