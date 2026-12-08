<?php

namespace craft\feedme\fields;

use Cake\Utility\Hash;
use craft\feedme\base\Field;
use craft\feedme\base\FieldInterface;
use craft\feedme\helpers\DataHelper;
use craft\fields\Link as LinkField;

/**
 *
 * @property-read string $mappingTemplate
 */
class Link extends Field implements FieldInterface
{
    // Properties
    // =========================================================================

    /**
     * @var string
     */
    public static string $name = 'Link';

    /**
     * @var string
     */
    public static string $class = LinkField::class;

    // Templates
    // =========================================================================

    /**
     * @inheritDoc
     */
    public function getMappingTemplate(): string
    {
        return 'feed-me/_includes/fields/link';
    }

    // Public Methods
    // =========================================================================

    /**
     * @inheritDoc
     */
    public function parseField(): mixed
    {
        $preppedData = [];

        $fields = Hash::get($this->fieldInfo, 'fields');

        if (!$fields) {
            return $this->parseLegacyMapping();
        }

        foreach ($fields as $subFieldHandle => $subFieldInfo) {
            $preppedData[$subFieldHandle] = DataHelper::fetchValue($this->feedData, $subFieldInfo, $this->feed);
        }

        if (empty(
            array_filter($preppedData, function($val) {
                return $val !== null;
            })
        )) {
            return null;
        }

        if (empty($preppedData['type'] ?? '')) {
            $preppedData['type'] = 'url';
        }

        // Protect against sending an empty array
        if (!$preppedData) {
            return null;
        }

        return $this->field->serializeValue(
            $this->field->normalizeValue($preppedData, $this->element),
            $this->element,
        );
    }

    // Private Methods
    // =========================================================================

    /**
     * Parses a flat mapping saved before Link fields had a dedicated parser.
     */
    private function parseLegacyMapping(): mixed
    {
        $value = $this->fetchValue();

        // see DefaultField::parseField() - allow empty strings when setting empty values
        if ($value === '' && $this->feed['setEmptyValues']) {
            return '';
        }

        if ($value === null || $value === '' || !is_scalar($value)) {
            return null;
        }

        $normalized = $this->field->normalizeValue((string)$value, $this->element);
        if ($normalized !== null) {
            $normalized = $this->field->normalizeValue([
                'type' => $normalized->getType(),
                'value' => (string)$value,
            ], $this->element);
        }

        return $this->field->serializeValue($normalized, $this->element);
    }
}
