<?php

namespace craft\feedme\tests\Unit\Services;

use Craft;
use craft\base\ElementInterface as CraftElementInterface;
use craft\base\FieldInterface;
use craft\base\MemoizableArray;
use craft\elements\Entry;
use craft\feedme\base\Field;
use craft\feedme\elements\Entry as EntryElement;
use craft\feedme\Plugin;
use craft\feedme\services\Process;
use craft\fieldlayoutelements\BaseField;
use craft\fieldlayoutelements\TitleField;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use ReflectionProperty;
use TypeError;

function createProcessFixture(array &$savedElements, ?array $fieldMapping = null): array
{
    $element = new class() extends Entry {
        public array $capturedFieldValues = [];
        public array $capturedAttributes = [];

        public function getFieldLayout(): ?FieldLayout
        {
            return new class() extends FieldLayout {
                public function getFieldByHandle(string $handle): ?FieldInterface
                {
                    return new PlainText(['handle' => $handle]);
                }
            };
        }

        public function setAttributes($values, $safeOnly = true): void
        {
            if (is_array($values)) {
                $this->capturedAttributes = array_merge($this->capturedAttributes, $values);
            }
        }

        public function setFieldValues(array $values): void
        {
            $this->capturedFieldValues = $values;
        }
    };

    $elementService = new class($element, $savedElements) extends EntryElement {
        public static string $name = 'Test';
        public static string $class = Entry::class;

        private Entry $stubElement;

        /** @var array<int, Entry> */
        private array $savedRef;

        public function __construct(Entry $stubElement, array &$savedRef)
        {
            $this->stubElement = $stubElement;
            $this->savedRef = &$savedRef;
            parent::__construct();
        }

        public function setModel($settings): CraftElementInterface
        {
            return $this->stubElement;
        }

        public function matchExistingElement($data, $settings): mixed
        {
            return null;
        }

        public function save($element, $settings): bool
        {
            $this->savedRef[] = $element;

            return true;
        }
    };

    $process = new Process();
    $prop = new ReflectionProperty(Process::class, '_service');
    $prop->setValue($process, $elementService);

    $throwingFieldClass = 'test\\ThrowingField';
    $throwingField = new class() extends Field {
        public static string $name = 'Throwing';
        public static string $class = 'test\\ThrowingField';

        public function parseField(): mixed
        {
            throw new TypeError('Cannot access offset of type string on string');
        }
    };

    $fieldsService = Plugin::$plugin->fields;
    $fieldsProp = new ReflectionProperty($fieldsService, '_fields');
    $originalFields = $fieldsProp->getValue($fieldsService);
    $fieldsProp->setValue($fieldsService, array_merge($originalFields, [
        $throwingFieldClass => $throwingField,
    ]));

    $nativeFieldsProp = new ReflectionProperty($fieldsService, '_nativeFields');
    $originalNativeFields = $nativeFieldsProp->getValue($fieldsService);
    $nativeFieldsProp->setValue($fieldsService, array_merge($originalNativeFields, [
        $throwingFieldClass => $throwingField,
    ]));

    $nativeLayout = new class() extends FieldLayout {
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
    $nativeLayout->type = $element::class;

    $craftFields = Craft::$app->getFields();
    $layoutsProp = new ReflectionProperty($craftFields, '_layouts');
    $originalLayouts = $layoutsProp->isInitialized($craftFields) ? $layoutsProp->getValue($craftFields) : null;
    $layoutsProp->setValue($craftFields, new MemoizableArray([$nativeLayout]));

    $feed = [
        'id' => 9999,
        'name' => 'Test Feed',
        'duplicateHandle' => ['add'],
        'singleton' => true,
        'fieldUnique' => [],
        'setEmptyValues' => false,
        'fieldMapping' => $fieldMapping ?? [
            'brokenField' => [
                'field' => $throwingFieldClass,
                'node' => 'broken',
            ],
            'goodField' => [
                'field' => 'unknown-default-field',
                'node' => 'good',
            ],
        ],
    ];

    $restore = function() use ($fieldsProp, $nativeFieldsProp, $fieldsService, $originalFields, $originalNativeFields, $layoutsProp, $craftFields, $originalLayouts) {
        $fieldsProp->setValue($fieldsService, $originalFields);
        $nativeFieldsProp->setValue($fieldsService, $originalNativeFields);
        $layoutsProp->setValue($craftFields, $originalLayouts);
    };

    return [$process, $feed, $element, $restore];
}

test('processFeed skips throwing field and imports remaining fields when continueOnError is true', function() {
    $savedElements = [];
    [$process, $feed, $element, $restore] = createProcessFixture($savedElements);

    try {
        $processedElementIds = [];
        $process->processFeed(
            0,
            $feed,
            $processedElementIds,
            ['broken' => '"Die Nacht der Museen"', 'good' => 'valid content'],
            0,
            true,
        );

        expect($savedElements)->toHaveCount(1);
        expect($element->capturedFieldValues)->toBe(['goodField' => 'valid content']);
    } finally {
        $restore();
    }
});

test('processFeed rethrows field parse exception when continueOnError is false', function() {
    $savedElements = [];
    [$process, $feed, $element, $restore] = createProcessFixture($savedElements);

    try {
        $processedElementIds = [];
        expect(fn() => $process->processFeed(
            0,
            $feed,
            $processedElementIds,
            ['broken' => '"Die Nacht der Museen"', 'good' => 'valid content'],
            0,
            false,
        ))->toThrow(TypeError::class, 'Cannot access offset of type string on string');

        expect($savedElements)->toHaveCount(0);
    } finally {
        $restore();
    }
});

test('processFeed skips throwing native field and imports remaining fields when continueOnError is true', function() {
    $savedElements = [];
    [$process, $feed, $element, $restore] = createProcessFixture($savedElements, [
        'brokenNativeField' => [
            'nativeField' => 'test\\ThrowingField',
            'node' => 'broken',
        ],
        'goodNativeField' => [
            'nativeField' => 'unknown-default-field',
            'node' => 'good',
        ],
    ]);

    try {
        $processedElementIds = [];
        $process->processFeed(
            0,
            $feed,
            $processedElementIds,
            ['broken' => '"Die Nacht der Museen"', 'good' => 'valid native'],
            0,
            true,
        );

        expect($savedElements)->toHaveCount(1);
        expect($element->capturedAttributes)->toBe(['goodNativeField' => 'valid native']);
    } finally {
        $restore();
    }
});

test('processFeed rethrows native field parse exception when continueOnError is false', function() {
    $savedElements = [];
    [$process, $feed, $element, $restore] = createProcessFixture($savedElements, [
        'brokenNativeField' => [
            'nativeField' => 'test\\ThrowingField',
            'node' => 'broken',
        ],
        'goodNativeField' => [
            'nativeField' => 'unknown-default-field',
            'node' => 'good',
        ],
    ]);

    try {
        $processedElementIds = [];
        expect(fn() => $process->processFeed(
            0,
            $feed,
            $processedElementIds,
            ['broken' => '"Die Nacht der Museen"', 'good' => 'valid native'],
            0,
            false,
        ))->toThrow(TypeError::class, 'Cannot access offset of type string on string');

        expect($savedElements)->toHaveCount(0);
    } finally {
        $restore();
    }
});
