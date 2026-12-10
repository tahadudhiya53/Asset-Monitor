<?php

namespace Tahadudhiya\AssetMonitor\detectors;

use Craft;
use craft\helpers\Assets as AssetsHelper;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use Tahadudhiya\AssetMonitor\enums\SourceState;

/**
 * What the built-in detectors share. Third-party detectors may extend it, but only need the
 * interface.
 */
abstract class BaseDetector implements UsageDetectorInterface
{
    /** @var list<string>|null */
    private static ?array $extensions = null;

    public function isEnabled(): bool
    {
        return true;
    }

    public function isRequired(): bool
    {
        return true;
    }

    /**
     * Every file extension Craft knows an asset kind for: what a path must end with to be read
     * as a possible asset reference.
     *
     * @return list<string>
     */
    public static function assetExtensions(): array
    {
        if (self::$extensions === null) {
            $extensions = [];

            foreach (AssetsHelper::getFileKinds() as $kind) {
                array_push($extensions, ...($kind['extensions'] ?? []));
            }

            self::$extensions = array_values(array_unique(array_map('strtolower', $extensions)));
        }

        return self::$extensions;
    }

    /**
     * Labels for current uses: one per state, such as "2 in current content, 1 in a draft".
     *
     * @param array<string, int> $states SourceState value => count.
     * @return list<string>
     */
    protected static function useLabels(string $what, array $states): array
    {
        $labels = [];

        foreach ($states as $state => $count) {
            if ($count > 0) {
                $labels[] = Craft::t('asset-monitor', '{what}: {count, number} ({state})', [
                    'what' => $what,
                    'count' => $count,
                    'state' => (SourceState::tryFrom($state) ?? SourceState::LIVE)->label(),
                ]);
            }
        }

        return $labels;
    }

    /**
     * @param list<int> $elementIds
     * @return array<string, int>
     */
    protected static function countStates(array $elementIds): array
    {
        $counts = [];

        foreach (AssetMonitor::getInstance()->getElementStates()->resolve($elementIds) as $resolved) {
            $counts[$resolved['state']->value] = ($counts[$resolved['state']->value] ?? 0) + 1;
        }

        return $counts;
    }
}
