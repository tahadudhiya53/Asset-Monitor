<?php

namespace Tahadudhiya\AssetMonitor\web\twig;

use Tahadudhiya\AssetMonitor\helpers\Charts;
use Tahadudhiya\AssetMonitor\helpers\Size;
use Tahadudhiya\AssetMonitor\services\Classification;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Helpers for Asset Monitor's control panel templates. Registered for control panel requests
 * only; nothing is added to front-end templates.
 */
class Extension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('amSize', [Size::class, 'format']),
            new TwigFunction('amPercent', [Size::class, 'percent']),
            new TwigFunction('amLinePoints', [Charts::class, 'linePoints']),
            new TwigFunction('amBarWidths', [Charts::class, 'barWidths']),
            new TwigFunction('amReason', [Classification::class, 'reasonText']),
            new TwigFunction('amSizeGroup', [Size::class, 'groupLabel']),
            new TwigFunction('amParams', [self::class, 'params']),
            new TwigFunction('amDate', [self::class, 'date']),
            new TwigFunction('amRecycleStatus', static fn(string $value) => \Tahadudhiya\AssetMonitor\enums\RecycleStatus::tryFrom($value) ?? \Tahadudhiya\AssetMonitor\enums\RecycleStatus::FAILED),
            new TwigFunction('amEnum', [self::class, 'enum']),
        ];
    }

    /**
     * An Asset Monitor enum case by its short class name and value, for templates.
     */
    public static function enum(string $name, string $value): ?\UnitEnum
    {
        $class = 'Tahadudhiya\\AssetMonitor\\enums\\' . $name;

        return preg_match('/^[A-Z][A-Za-z]+$/', $name) && enum_exists($class) && is_subclass_of($class, \BackedEnum::class) ? $class::tryFrom($value) : null;
    }

    /**
     * A date stored by Asset Monitor (UTC, database format) as a DateTime, for Craft's date filters.
     */
    public static function date(mixed $value): ?\DateTime
    {
        if ($value instanceof \DateTime) {
            return $value;
        }

        return is_string($value) && $value !== '' ? (\craft\helpers\DateTimeHelper::toDateTime($value) ?: null) : null;
    }

    /**
     * Query string parameters for a list URL: the current filters with some changed. Dates become
     * YYYY-MM-DD; empty values are left out.
     *
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $override
     * @return array<string, scalar>
     */
    public static function params(array $criteria, array $override = []): array
    {
        $params = [];

        foreach (array_merge($criteria, $override) as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            }

            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }

            $params[$key] = $value;
        }

        // Craft's own route parameter, when URLs aren't rewritten.
        unset($params[\Craft::$app->getConfig()->getGeneral()->pathParam]);

        if (($params['page'] ?? 1) == 1) {
            unset($params['page']);
        }

        return $params;
    }
}
