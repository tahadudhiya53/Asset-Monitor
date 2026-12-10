<?php

namespace Tahadudhiya\AssetMonitor\errors;

/** Another scan is queued or running; only one runs at a time. */
class ScanInProgressException extends \RuntimeException
{
}
