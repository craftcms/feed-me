<?php

namespace craft\feedme\base;

use ArrayAccess;
use Cake\Utility\Hash;
use Craft;
use craft\base\Component;
use craft\errors\ElementNotFoundException;
use craft\feedme\helpers\DataHelper;
use craft\feedme\Plugin;
use craft\helpers\Json;
use Throwable;
use yii\base\Exception;

/**
 *
 * @property-read mixed $name
 * @property-read mixed $fieldClass
 * @property-read mixed $class
 * @property-read mixed $elementType
 */
abstract class Field extends Component
{
    // Properties
    // =========================================================================

    /**
     * @var mixed
     */
    public mixed $feedData = null;

    /**
     * @var string|null
     */
    public ?string $fieldHandle = null;

    /**
     * @var mixed
     */
    public mixed $fieldInfo = null;

    /**
     * @var mixed
     */
    public mixed $field = null;

    /**
     * @var mixed
     */
    public mixed $feed = null;

    /**
     * @var mixed
     */
    public mixed $element = null;


    // Public Methods
    // =========================================================================

    /**
     * @return mixed
     */
    public function getName(): string
    {
        /** @phpstan-ignore-next-line */
        return static::$name;
    }

    /**
     * @return string
     */
    public function getClass(): string
    {
        return get_class($this);
    }

    /**
     * @return mixed
     */
    public function getFieldClass(): string
    {
        /** @phpstan-ignore-next-line */
        return static::$class;
    }

    /**
     * @return mixed
     */
    public function getElementType(): string
    {
        /** @phpstan-ignore-next-line */
        return static::$elementType;
    }


    // Templates
    // =========================================================================

    // public function getMappingTemplate(): string
    // {
    //     return 'feed-me/_includes/fields/default';
    // }


    // Public Methods
    // =========================================================================

    /**
     * @return array|ArrayAccess|mixed|string|null
     */
    public function fetchSimpleValue(): mixed
    {
        return DataHelper::fetchSimpleValue($this->feedData, $this->fieldInfo);
    }

    /**
     * @return array|ArrayAccess|mixed
     */
    public function fetchArrayValue(): mixed
    {
        return DataHelper::fetchArrayValue($this->feedData, $this->fieldInfo, 'node', $this->feed);
    }

    /**
     * @return array|\ArrayAccess|mixed
     */
    public function fetchDefaultArrayValue()
    {
        return DataHelper::fetchDefaultArrayValue($this->fieldInfo);
    }

    /**
     * @return array|ArrayAccess|mixed|null
     */
    public function fetchValue(): mixed
    {
        return DataHelper::fetchValue($this->feedData, $this->fieldInfo, $this->feed);
    }

    // Protected Methods
    // =========================================================================

    /**
     * Save native field data on the elements.
     *
     * @param array $elementIds
     * @param string|null $nodeKey
     * @return void
     * @throws Throwable
     * @throws ElementNotFoundException
     * @throws Exception
     * @since 6.10.0
     */
    protected function populateNativeFields(array $elementIds, string $nodeKey = null): void
    {
        $this->populateFields($elementIds, $nodeKey, 'native');
    }

    /**
     * @param array $elementIds
     * @param string|null $nodeKey
     * @return void
     * @throws Throwable
     * @throws ElementNotFoundException
     * @throws Exception
     */
    protected function populateElementFields(array $elementIds, string $nodeKey = null): void
    {
        $this->populateFields($elementIds, $nodeKey);
    }

    /**
     * @param array $elementIds Array of elementIds to populate.
     * @param string|null $nodeKey
     * @param string $fieldType Type of field to populate, can be `custom` or `native`.
     * @return void
     * @throws Throwable
     * @throws ElementNotFoundException
     * @throws Exception
     */
    private function populateFields(array $elementIds, string $nodeKey = null, string $fieldType = 'custom'): void
    {
        $elementsService = Craft::$app->getElements();
        $fieldTypeKey = $fieldType === 'custom' ? 'fields' : 'nativeFields';
        $fields = Hash::get($this->fieldInfo, $fieldTypeKey);

        $fieldData = [];

        foreach ($elementIds as $key => $elementId) {
            foreach ($fields as $fieldHandle => $fieldInfo) {
                $default = Hash::get($fieldInfo, 'default');

                // Because we're dealing with an element which always has array content, we need to fetch our content
                // in the same way, as it'll be parsed as an array, despite the actual values being likely a single value
                // Even if it's an array of one size (importing one element), that's fine!
                // There may be no data for it at all, e.g. when a Matrix block doesn't have the node
                $fieldValue = DataHelper::fetchArrayValue($this->feedData, $fieldInfo, 'node', $this->feed) ?? [];

                // Arrayed content doesn't provide defaults because it's unable to determine how many items it _should_ return
                // This also checks if there was any data that corresponds on the same array index/level as our element
                $value = Hash::get($fieldValue, $nodeKey ?? $key, $default);

                if (!empty($value) || $this->feed['setEmptyValues']) {
                    $fieldData[$elementId][$fieldHandle] = $value;
                }
            }
        }

        // Now, for each element, we need to save the contents
        foreach ($fieldData as $elementId => $fieldContent) {
            $element = $elementsService->getElementById($elementId, null, Hash::get($this->feed, 'siteId'));

            if ($fieldType === 'native') {
                $element->setAttributes($fieldContent, false);
            } else {
                $element->setFieldValues($fieldContent);
            }

            Plugin::debug([
                $this->fieldHandle => [
                    $elementId => $fieldContent,
                ],
            ]);

            if (!$elementsService->saveElement($element, true, true, Hash::get($this->feed, 'updateSearchIndexes'))) {
                Plugin::error('`{handle}` - Unable to save sub-field: `{e}`.', ['e' => Json::encode($element->getErrors()), 'handle' => $this->fieldHandle]);
            }

            Plugin::info('`{handle}` - Processed {name} [`#{id}`]({url}) sub-fields with content: `{content}`.', ['name' => $element::displayName(), 'id' => $elementId, 'url' => $element->cpEditUrl, 'handle' => $this->fieldHandle, 'content' => Json::encode($fieldContent)]);
        }
    }

    /**
     * Get numerical node key from node name.
     * E.g. if $nodeName is authors/1/author/name, the $nodeKey should be 1
     *
     * @param $nodeName
     * @return mixed|null
     */
    protected function getArrayKeyFromNode($nodeName)
    {
        $nodeKey = null;

        if (!empty($nodeName)) {
            preg_match('/\/(\d+)\//', $nodeName, $matches);
            if (isset($matches[1])) {
                $nodeKey = $matches[1];
            }
        }

        return $nodeKey;
    }
}
