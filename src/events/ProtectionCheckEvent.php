<?php

namespace Tahadudhiya\AssetMonitor\events;

use craft\elements\Asset;
use yii\base\Event;

/**
 * Lets other code protect assets by its own rules. Set `$protection` to a short reason, such as
 * "Used by the mobile app", and the asset is never offered for cleanup.
 */
class ProtectionCheckEvent extends Event
{
    public Asset $asset;

    /** Why the asset is protected, or null. Handlers should not clear a reason set by another. */
    public ?string $protection = null;
}
