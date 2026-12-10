<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\elements\Asset;
use craft\elements\User;
use craft\models\Volume;
use yii\base\Component;

/**
 * Who may see which assets through Asset Monitor: exactly what Craft's own asset permissions allow.
 *
 * Lists, totals, exports and usage evidence apply {@see condition()} in SQL, so nobody learns of an
 * asset through Asset Monitor that Craft's Assets screen would hide from them. Console commands
 * (no user) see everything, as Craft's own console commands do.
 */
class Access extends Component
{
    /**
     * IDs of volumes whose assets the user may view; every volume for an admin or the console.
     *
     * @return list<int>
     */
    public function viewableVolumeIds(?User $user): array
    {
        // Not cached: permissions can change between jobs of a long-running worker.
        return array_values(array_map(
            static fn(Volume $volume): int => (int)$volume->id,
            array_filter(Craft::$app->getVolumes()->getAllVolumes(), static fn(Volume $volume): bool => $user === null || $user->admin || $user->can("viewAssets:$volume->uid")),
        ));
    }

    /**
     * Volumes the user may only see their own uploads in.
     *
     * @return list<int>
     */
    public function ownUploadsOnlyVolumeIds(?User $user): array
    {
        if ($user === null || $user->admin) {
            return [];
        }

        $ids = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            if ($user->can("viewAssets:$volume->uid") && !$user->can("viewPeerAssets:$volume->uid")) {
                $ids[] = (int)$volume->id;
            }
        }

        return $ids;
    }

    /**
     * The SQL condition limiting rows to assets the user may view. `$assets` is the alias of
     * Craft's `assets` table in the query.
     *
     * @return array<int|string, mixed>
     */
    public function condition(?User $user, string $assets = 'assets'): array
    {
        if ($user === null || $user->admin) {
            return [];
        }

        $volumeIds = $this->viewableVolumeIds($user);

        if ($volumeIds === []) {
            return ['0=1'];
        }

        $ownOnly = $this->ownUploadsOnlyVolumeIds($user);
        $condition = ['and', ["$assets.volumeId" => $volumeIds]];

        if ($ownOnly !== []) {
            $condition[] = ['or', ['not', ["$assets.volumeId" => $ownOnly]], ["$assets.uploaderId" => $user->id]];
        }

        return $condition;
    }

    /** Whether the user may view one asset, by Craft's own rules. */
    public function canView(Asset $asset, ?User $user): bool
    {
        return $user === null || Craft::$app->getElements()->canView($asset, $user);
    }

    /** Whether the user may delete one asset, by Craft's own rules (volume and peer permissions). */
    public function canDelete(Asset $asset, ?User $user): bool
    {
        return $user === null || Craft::$app->getElements()->canDelete($asset, $user);
    }

    /** Whether the user may save one asset (used before changing what references it). */
    public function canSave(\craft\base\ElementInterface $element, ?User $user): bool
    {
        return $user === null || Craft::$app->getElements()->canSave($element, $user);
    }
}
