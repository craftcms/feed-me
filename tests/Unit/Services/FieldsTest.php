<?php

namespace craft\feedme\tests\Unit\Services;

use Craft;
use craft\base\FieldInterface;
use craft\base\MemoizableArray;
use craft\elements\Entry;
use craft\feedme\events\FieldEvent;
use craft\feedme\fields\Assets;
use craft\feedme\fields\DefaultField;
use craft\feedme\Plugin;
use craft\feedme\services\Fields;
use craft\fieldlayoutelements\BaseField;
use craft\fieldlayoutelements\TitleField;
use craft\fields\Assets as AssetsField;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use ReflectionProperty;
use yii\base\Event;

test('create field returns field service instance', function() {
    $field = Plugin::$plugin->fields->createField(Assets::class);

    expect($field)->toBeInstanceOf(Assets::class);
});

test('get registered field returns service for known craft field class', function() {
    $field = Plugin::$plugin->fields->getRegisteredField(AssetsField::class);

    expect($field)->toBeInstanceOf(Assets::class);
});

test('get registered field falls back to default field for unknown handle', function() {
    $field = Plugin::$plugin->fields->getRegisteredField('not-a-real-handle');

    expect($field)->toBeInstanceOf(DefaultField::class);
});

test('get registered native field falls back to default field for unknown handle', function() {
    $field = Plugin::$plugin->fields->getRegisteredNativeField('not-a-real-handle');

    expect($field)->toBeInstanceOf(DefaultField::class);
});

test('fields list returns handle to display name map', function() {
    $list = Plugin::$plugin->fields->fieldsList();

    expect($list)->toHaveKey(AssetsField::class);
    expect($list[AssetsField::class])->toBe(Assets::$name);
});

test('get registered fields returns the post init registry not the raw class list', function() {
    // `getRegisteredFields()` is meant to build/return the raw list of field-service class
    // names to register (see the hardcoded list + EVENT_REGISTER_FEED_ME_FIELDS in its own
    // body), but its short-circuit cache (`$_fields`) is the exact same private property that
    // `init()` - which always runs first, since the plugin singleton is constructed once per
    // process - overwrites with a `[craftFieldClass => fieldServiceInstance]` map instead. So
    // by the time any test can call this, it no longer returns the class list at all - it
    // returns the post-init registry. Documenting the current behavior here.
    $registered = Plugin::$plugin->fields->getRegisteredFields();

    expect($registered)->toHaveKey(AssetsField::class);
    expect($registered[AssetsField::class])->toBeInstanceOf(Assets::class);
});

test('beforeParseField event modifications to feedData and fieldInfo are applied', function() {
    $handler = function(FieldEvent $event) {
        $event->feedData['body'] = 'sanitized value';
        $event->fieldInfo['node'] = 'body';
    };

    Event::on(Fields::class, Fields::EVENT_BEFORE_PARSE_FIELD, $handler);

    try {
        $element = new class() extends Entry {
            public function getFieldLayout(): ?FieldLayout
            {
                return new class() extends FieldLayout {
                    public function getFieldByHandle(string $handle): ?FieldInterface
                    {
                        return new PlainText(['handle' => $handle]);
                    }
                };
            }
        };

        $parsed = Plugin::$plugin->fields->parseField(
            ['id' => 1, 'setEmptyValues' => false],
            $element,
            ['body' => '"quoted"'],
            'body',
            ['field' => 'unknown-default-field', 'node' => 'wrong-node'],
        );

        expect($parsed)->toBe('sanitized value');
    } finally {
        Event::off(Fields::class, Fields::EVENT_BEFORE_PARSE_FIELD, $handler);
    }
});

test('beforeParseNativeField event modifications to feedData and fieldInfo are applied', function() {
    $handler = function(FieldEvent $event) {
        $event->feedData['title'] = 'sanitized native value';
        $event->fieldInfo['node'] = 'title';
    };

    $element = new Entry();
    $layout = new class() extends FieldLayout {
        public function getField(callable|string $filter): BaseField
        {
            return new class() extends TitleField {
                public function normalizeValue(mixed $value): mixed
                {
                    return $value;
                }

                public function serializeValue(mixed $value): mixed
                {
                    return $value;
                }
            };
        }
    };
    $layout->type = $element::class;

    $craftFields = Craft::$app->getFields();
    $layoutsProp = new ReflectionProperty($craftFields, '_layouts');
    $originalLayouts = $layoutsProp->isInitialized($craftFields) ? $layoutsProp->getValue($craftFields) : null;
    $layoutsProp->setValue($craftFields, new MemoizableArray([$layout]));

    Event::on(Fields::class, Fields::EVENT_BEFORE_PARSE_NATIVE_FIELD, $handler);

    try {
        $parsed = Plugin::$plugin->fields->parseNativeField(
            ['id' => 1, 'setEmptyValues' => false],
            $element,
            ['title' => '"quoted"'],
            'title',
            ['nativeField' => 'unknown-default-field', 'node' => 'wrong-node'],
        );

        expect($parsed)->toBe('sanitized native value');
    } finally {
        Event::off(Fields::class, Fields::EVENT_BEFORE_PARSE_NATIVE_FIELD, $handler);
        $layoutsProp->setValue($craftFields, $originalLayouts);
    }
});
