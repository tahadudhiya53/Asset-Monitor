<?php

namespace Tahadudhiya\AssetMonitor\services;

use craft\db\Query;
use craft\db\Table;
use Tahadudhiya\AssetMonitor\enums\SourceState;
use yii\base\Component;

/**
 * Whether content holding a reference is current, a draft, a revision or in the trash, and which
 * top-level element it belongs to.
 *
 * A nested element (a Matrix block, a CKEditor nested entry) takes the state of what owns it,
 * followed up through Craft's `elements_owners` to the top. An element may have several owners (a
 * canonical entry and a draft sharing an unchanged block): it is current if any chain of owners
 * leads to current content, otherwise a draft if any leads to a draft, then a revision, then the
 * trash. Read with a fixed number of queries per batch, never per element.
 */
class ElementStates extends Component
{
    private const MAX_DEPTH = 10;

    /**
     * @param list<int> $elementIds
     * @return array<int, array{state: SourceState, rootId: int}>
     */
    public function resolve(array $elementIds): array
    {
        $elementIds = array_values(array_unique(array_filter(array_map('intval', $elementIds))));

        if ($elementIds === []) {
            return [];
        }

        $own = [];
        $owners = [];
        $pending = $elementIds;

        for ($depth = 0; $pending !== [] && $depth <= self::MAX_DEPTH; $depth++) {
            $pending = array_values(array_diff($pending, array_keys($own)));

            if ($pending === []) {
                break;
            }

            foreach (array_chunk($pending, 1000) as $chunk) {
                foreach ((new Query())->select(['id', 'draftId', 'revisionId', 'dateDeleted'])->from(Table::ELEMENTS)->where(['id' => $chunk])->all() as $row) {
                    $own[(int)$row['id']] = match (true) {
                        $row['dateDeleted'] !== null => SourceState::TRASHED,
                        $row['revisionId'] !== null => SourceState::REVISION,
                        $row['draftId'] !== null => SourceState::DRAFT,
                        default => SourceState::LIVE,
                    };
                }

                foreach ((new Query())->select(['elementId', 'ownerId'])->from(Table::ELEMENTS_OWNERS)->where(['elementId' => $chunk])->all() as $row) {
                    $owners[(int)$row['elementId']][] = (int)$row['ownerId'];
                }
            }

            $next = [];

            foreach ($pending as $id) {
                foreach ($owners[$id] ?? [] as $ownerId) {
                    if (!isset($own[$ownerId])) {
                        $next[] = $ownerId;
                    }
                }
            }

            $pending = array_values(array_unique($next));
        }

        $result = [];

        foreach ($elementIds as $id) {
            $result[$id] = $this->walk($id, $own, $owners, 0, []);
        }

        return $result;
    }

    /**
     * @param array<int, SourceState> $own
     * @param array<int, list<int>> $owners
     * @param array<int, true> $seen
     * @return array{state: SourceState, rootId: int}
     */
    private function walk(int $id, array $own, array $owners, int $depth, array $seen): array
    {
        // An element missing from the table was hard-deleted meanwhile: nothing current holds it.
        $state = $own[$id] ?? SourceState::TRASHED;

        if ($state !== SourceState::LIVE || empty($owners[$id]) || $depth >= self::MAX_DEPTH || isset($seen[$id])) {
            return ['state' => $state, 'rootId' => $id];
        }

        $seen[$id] = true;
        $best = null;
        $rank = [SourceState::LIVE->value => 0, SourceState::DRAFT->value => 1, SourceState::REVISION->value => 2, SourceState::TRASHED->value => 3];

        foreach ($owners[$id] as $ownerId) {
            $owner = $this->walk($ownerId, $own, $owners, $depth + 1, $seen);

            if ($best === null || $rank[$owner['state']->value] < $rank[$best['state']->value]) {
                $best = $owner;
            }
        }

        return $best;
    }
}
