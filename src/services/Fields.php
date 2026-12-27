<?php

namespace craft\feedme\services;

use Cake\Utility\Hash;
use Craft;
use craft\base\Component;
use craft\base\ComponentInterface;
use craft\base\FieldInterface as CraftFieldInterface;
use craft\base\FieldLayoutElement;
use craft\errors\FieldNotFoundException;
use craft\errors\MissingComponentException;
use craft\feedme\base\FieldInterface;
use craft\feedme\events\FieldEvent;
use craft\feedme\events\RegisterFeedMeFieldsEvent;
use craft\feedme\fieldlayoutelements\addresses\AddressField;
use craft\feedme\fieldlayoutelements\addresses\FullNameField;
use craft\feedme\fieldlayoutelements\addresses\LatLongField;
use craft\feedme\fieldlayoutelements\assets\Alt;
use craft\feedme\fields\Addresses;
use craft\feedme\fields\Assets;
use craft\feedme\fields\CalendarEvents;
use craft\feedme\fields\Categories;
use craft\feedme\fields\Checkboxes;
use craft\feedme\fields\CommerceProducts;
use craft\feedme\fields\CommerceVariants;
use craft\feedme\fields\ContentBlock;
use craft\feedme\fields\Country;
use craft\feedme\fields\Date;
use craft\feedme\fields\DefaultField;
use craft\feedme\fields\DigitalProducts;
use craft\feedme\fields\Dropdown;
use craft\feedme\fields\Entries;
use craft\feedme\fields\EntriesSubset;
use craft\feedme\fields\GoogleMaps;
use craft\feedme\fields\Icon;
use craft\feedme\fields\Lightswitch;
use craft\feedme\fields\Link;
use craft\feedme\fields\Linkit;
use craft\feedme\fields\Mapbox;
use craft\feedme\fields\Matrix;
use craft\feedme\fields\MissingField;
use craft\feedme\fields\Money;
use craft\feedme\fields\MultiSelect;
use craft\feedme\fields\Number;
use craft\feedme\fields\RadioButtons;
use craft\feedme\fields\SimpleMap;
use craft\feedme\fields\SmartMap;
use craft\feedme\fields\SuperTable;
use craft\feedme\fields\Table;
use craft\feedme\fields\Tags;
use craft\feedme\fields\Time;
use craft\feedme\fields\TypedLink;
use craft\feedme\fields\Users;
use craft\feedme\helpers\FieldHelper;
use craft\helpers\Component as ComponentHelper;
use yii\base\InvalidConfigException;

/**
 *
 * @property-read array $registeredFields
 */
class Fields extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_REGISTER_FEED_ME_FIELDS = 'registerFeedMeFields';
    public const EVENT_BEFORE_PARSE_FIELD = 'onBeforeParseField';
    public const EVENT_AFTER_PARSE_FIELD = 'onAfterParseField';

    /**
     * @since 6.10.0
     */
    public const EVENT_BEFORE_PARSE_NATIVE_FIELD = 'onBeforeParseNativeField';
    /**
     * @since 6.10.0
     */
    public const EVENT_AFTER_PARSE_NATIVE_FIELD = 'onAfterParseNativeField';


    // Properties
    // =========================================================================

    /**
     * @var array
     */
    private array $_fields = [];

    /**
     * @var array
     */
    private array $_nativeFields = [];

    // Public Methods
    // =========================================================================

    /**
     * @inheritDoc
     */
    public function init(): void
    {
        parent::init();

        foreach ($this->getRegisteredFields() as $fieldClass) {
            $field = $this->createField($fieldClass);

            // Does this field exist in Craft right now?
            if (!class_exists($field::$class)) {
                continue;
            }

            $handle = FieldHelper::fieldClass($field::$class);

            $this->_fields[$handle] = $field;
        }

        foreach ($this->getRegisteredNativeFields() as $fieldClass) {
            $field = $this->createField($fieldClass);

            // Does this native field exist in Craft right now?
            if (!class_exists($field::$class)) {
                continue;
            }

            $handle = FieldHelper::fieldClass($field::$class);

            $this->_nativeFields[$handle] = $field;
        }
    }

    /**
     * @param $handle
     * @return ComponentInterface|MissingDataType|mixed
     * @throws InvalidConfigException
     */
    public function getRegisteredField($handle): mixed
    {
        return $this->_fields[FieldHelper::fieldClass($handle)] ?? $this->createField(DefaultField::class);
    }

    /**
     * @param $handle
     * @return ComponentInterface|mixed
     * @throws InvalidConfigException
     * @since 6.10.0
     */
    public function getRegisteredNativeField($handle): mixed
    {
        return $this->_nativeFields[FieldHelper::fieldClass($handle)] ?? $this->createField(DefaultField::class);
    }

    /**
     * @return array
     */
    public function fieldsList(): array
    {
        $list = [];

        foreach ($this->_fields as $handle => $field) {
            $list[$handle] = $field::$name;
        }

        return $list;
    }

    /**
     * @return array
     */
    public function getRegisteredFields(): array
    {
        if (count($this->_fields)) {
            return $this->_fields;
        }

        $event = new RegisterFeedMeFieldsEvent([
            'fields' => [
                Addresses::class,
                Assets::class,
                Categories::class,
                Checkboxes::class,
                CommerceProducts::class,
                CommerceVariants::class,
                ContentBlock::class,
                Country::class,
                Date::class,
                Dropdown::class,
                Entries::class,
                Icon::class,
                Lightswitch::class,
                Link::class,
                Matrix::class,
                MultiSelect::class,
                Number::class,
                Money::class,
                RadioButtons::class,
                Table::class,
                Tags::class,
                Time::class,
                Users::class,

                // Third-Party
                CalendarEvents::class,
                DigitalProducts::class,
                EntriesSubset::class,
                GoogleMaps::class,
                Linkit::class,
                Mapbox::class,
                SimpleMap::class,
                SmartMap::class,
                SuperTable::class,
                TypedLink::class,
            ],
        ]);

        $this->trigger(self::EVENT_REGISTER_FEED_ME_FIELDS, $event);

        return $event->fields;
    }


    /**
     * @return array
     * @since 6.10.0
     */
    public function getRegisteredNativeFields(): array
    {
        if (count($this->_nativeFields)) {
            return $this->_nativeFields;
        }

        $event = new RegisterFeedMeFieldsEvent([
            'nativeFields' => [
                AddressField::class, // address field within addresses
                LatLongField::class, // lat/long field within addresses
                FullNameField::class, // full name field within addresses
                Alt::class,
            ],
        ]);

        $this->trigger(self::EVENT_REGISTER_FEED_ME_FIELDS, $event);

        return $event->nativeFields;
    }

    /**
     * @param $config
     * @return FieldInterface
     * @throws InvalidConfigException
     */
    public function createField($config): FieldInterface
    {
        if (is_string($config)) {
            $config = ['type' => $config];
        }

        try {
            $field = ComponentHelper::createComponent($config, FieldInterface::class);
        } catch (MissingComponentException $e) {
            $config['errorMessage'] = $e->getMessage();
            $config['expectedType'] = $config['type'];
            unset($config['type']);

            $field = new MissingField($config);
        }

        /** @var FieldInterface $field */
        return $field;
    }

    /**
     * @param $feed
     * @param $element
     * @param $feedData
     * @param $fieldHandle
     * @param $fieldInfo
     * @return mixed
     */
    public function parseField($feed, $element, $feedData, $fieldHandle, $fieldInfo): mixed
    {
        if ($this->hasEventHandlers(self::EVENT_BEFORE_PARSE_FIELD)) {
            $event = new FieldEvent([
                'feedData' => $feedData,
                'fieldHandle' => $fieldHandle,
                'fieldInfo' => $fieldInfo,
                'element' => $element,
                'feed' => $feed,
            ]);
            $this->trigger(self::EVENT_BEFORE_PARSE_FIELD, $event);

            $feedData = $event->feedData;
            $fieldHandle = $event->fieldHandle;
            $fieldInfo = $event->fieldInfo;
            $element = $event->element;
            $feed = $event->feed;
        }

        $fieldClassHandle = Hash::get($fieldInfo, 'field');

        // if category groups or tag groups have been entrified, the fields for them could have been entrified too;
        // get the field by handle, check if the type hasn't changed since the feed was last saved;
        // if it hasn't changed - proceed as before
        // if it has changed - assume that we've entrified and adjust the $fieldClassHandle
        $field = $element->getFieldLayout()->getFieldByHandle($fieldHandle);
        if (
            !$field instanceof $fieldClassHandle &&
            ($field instanceof \craft\fields\Categories || $field instanceof \craft\fields\Tags)
        ) {
            $fieldClassHandle = \craft\fields\Entries::class;
        }

        // Find the class to deal with the attribute
        $class = $this->getRegisteredField($fieldClassHandle);
        $class->feedData = $feedData;
        $class->fieldHandle = $fieldHandle;
        $class->fieldInfo = $fieldInfo;
        $class->field = $field;
        $class->element = $element;
        $class->feed = $feed;

        // Get that sweet data
        $parsedValue = $class->parseField();

        // We don't really want to set an empty array on fields, which is dangerous for existing date (elements)
        // But empty strings and booleans are totally fine, and desirable.
        // if (is_array($parsedValue) && empty($parsedValue)) {
        //     $parsedValue = null;
        // }

        $event = new FieldEvent([
            'feedData' => $feedData,
            'fieldHandle' => $fieldHandle,
            'fieldInfo' => $fieldInfo,
            'element' => $element,
            'feed' => $feed,
            'parsedValue' => $parsedValue,
        ]);
        $this->trigger(self::EVENT_AFTER_PARSE_FIELD, $event);
        return $event->parsedValue;
    }

    /**
     * @param $feed
     * @param $element
     * @param $feedData
     * @param $fieldHandle
     * @param $fieldInfo
     * @return mixed
     * @since 6.10.0
     */
    public function parseNativeField($feed, $element, $feedData, $fieldHandle, $fieldInfo): mixed
    {
        if ($this->hasEventHandlers(self::EVENT_BEFORE_PARSE_NATIVE_FIELD)) {
            $event = new FieldEvent([
                'feedData' => $feedData,
                'fieldHandle' => $fieldHandle,
                'fieldInfo' => $fieldInfo,
                'element' => $element,
                'feed' => $feed,
            ]);
            $this->trigger(self::EVENT_BEFORE_PARSE_NATIVE_FIELD, $event);

            $feedData = $event->feedData;
            $fieldHandle = $event->fieldHandle;
            $fieldInfo = $event->fieldInfo;
            $element = $event->element;
            $feed = $event->feed;
        }

        $fieldClassHandle = Hash::get($fieldInfo, 'nativeField');

        $fieldLayout = Craft::$app->getFields()->getLayoutByType($element::class);
        $field = $fieldLayout->getField($fieldHandle);

        // Find the class to deal with the attribute
        $class = $this->getRegisteredNativeField($fieldClassHandle);
        $class->feedData = $feedData;
        $class->fieldHandle = $fieldHandle;
        $class->fieldInfo = $fieldInfo;
        $class->field = $field;
        $class->element = $element;
        $class->feed = $feed;

        // Get that sweet data
        $parsedValue = $class->parseField();

        $event = new FieldEvent([
            'feedData' => $feedData,
            'fieldHandle' => $fieldHandle,
            'fieldInfo' => $fieldInfo,
            'element' => $element,
            'feed' => $feed,
            'parsedValue' => $parsedValue,
        ]);
        $this->trigger(self::EVENT_AFTER_PARSE_NATIVE_FIELD, $event);
        return $event->parsedValue;
    }

    /**
     * @param FieldLayoutElement $layoutElement
     * @return CraftFieldInterface|null
     */
    public function getFieldFromLayoutElement($layoutElement)
    {
        try {
            $field = $layoutElement->getField();
        } catch (FieldNotFoundException $e) {
            // if we can't find the field - return null
            return null;
        }

        return $field;
    }
}
