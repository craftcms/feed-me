<?php

namespace craft\feedme\fields;

use Cake\Utility\Hash;
use craft\feedme\base\Field;
use craft\feedme\base\FieldInterface;
use craft\feedme\helpers\DataHelper;
use craft\feedme\Plugin;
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

        return $this->serializeLink($preppedData);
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

        $value = (string)$value;

        // Process renders Twig shorthand after every field is parsed, but only in strings
        if (str_contains($value, '{') && Plugin::$plugin->service->getConfig('parseTwig', $this->feed['id'])) {
            return $value;
        }

        // Craft detects the link type from a string, but only normalizes the value (such as
        // adding `https://`) when it's given the type
        $link = $this->field->normalizeValue($value, $this->element);

        return $this->serializeLink($link ? ['type' => $link->getType(), 'value' => $value] : null);
    }

    /**
     * Returns the link the way Craft serializes it, so DataHelper::compareElementContent() can
     * match it against the element's existing value.
     */
    private function serializeLink(?array $link): mixed
    {
        $link = $this->field->normalizeValue($link, $this->element);

        // Process skips null values, so an empty link has to be an empty string to clear
        // the field when setting empty values. DefaultField::parseField() does the same.
        if ($link === null) {
            return $this->feed['setEmptyValues'] ? '' : null;
        }

        return $this->field->serializeValue($link, $this->element);
    }
}
