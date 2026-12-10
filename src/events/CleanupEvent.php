<?php

namespace Tahadudhiya\AssetMonitor\events;

use yii\base\Event;

/**
 * An asset was moved to the recycle bin, restored or permanently deleted. Handlers run after the
 * change and can't stop it; to keep an asset from cleanup, protect it ({@see ProtectionCheckEvent}).
 */
class CleanupEvent extends Event
{
    /** cleanup, restore or purge. */
    public string $action;

    /** The recycle bin entry. */
    public int $recycleBinId;

    public int $assetId;

    public int $bytes = 0;
}
