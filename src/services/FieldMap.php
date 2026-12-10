<?php

namespace Tahadudhiya\AssetMonitor\services;

use Craft;
use craft\base\FieldInterface;
use yii\base\Component;

/**
 * Which field a piece of stored content belongs to. Craft 5 keeps field values in
 * `elements_sites.content` as JSON keyed by the UID of the field's place in a field layout; this
 * maps those keys to the field's name, handle and type, so evidence can say "Body (body)".
 */
class FieldMap extends Component
{
    /** @var array<string, array{id: int, handle: string, name: string, type: string}>|null */
    private ?array $map = null;

    /**
     * @return array{id: int, handle: string, name: string, type: string}|null
     */
    public function forLayoutElement(string $uid): ?array
    {
        if ($this->map === null) {
            $this->map = [];

            foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
                foreach ($layout->getCustomFields() as $field) {
                    $elementUid = $field->layoutElement?->uid;

                    if ($elementUid !== null) {
                        $this->map[$elementUid] = self::describe($field);
                    }
                }
            }
        }

        return $this->map[$uid] ?? null;
    }

    /**
     * @return array{id: int, handle: string, name: string, type: string}|null
     */
    public function forId(?int $fieldId): ?array
    {
        if ($fieldId === null) {
            return null;
        }

        $field = Craft::$app->getFields()->getFieldById($fieldId);

        return $field !== null ? self::describe($field) : null;
    }

    public function reset(): void
    {
        $this->map = null;
    }

    /**
     * @return array{id: int, handle: string, name: string, type: string}
     */
    private static function describe(FieldInterface $field): array
    {
        return ['id' => (int)$field->id, 'handle' => (string)$field->handle, 'name' => (string)$field->name, 'type' => $field::class];
    }
}
