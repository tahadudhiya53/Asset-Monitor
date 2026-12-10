<?php

namespace Tahadudhiya\AssetMonitor\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * The few styles and scripts Asset Monitor's pages add to Craft's own: cards, charts, the bulk
 * bar, scan progress, confirmations. Plain files, no build step, no UI framework.
 */
class CpAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CraftCpAsset::class];
        $this->css = ['cp.css'];
        $this->js = ['cp.js'];

        parent::init();
    }
}
