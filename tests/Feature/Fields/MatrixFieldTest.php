<?php

namespace craft\feedme\tests\Feature\Fields;

use Craft;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\feedme\events\AssetFilenameEvent;
use craft\feedme\fields\Assets;
use craft\feedme\fields\Matrix;
use craft\feedme\tests\Helpers\ElementFactory;
use craft\feedme\tests\Helpers\FeedOptions;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\fields\Matrix as MatrixField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Volume;
use ReflectionProperty;
use yii\base\Event;

beforeEach(function() {
    // Assets get their `alt` from a native sub-field and a caption from a custom one, so the
    // volume needs a Plain Text field in its layout for that
    $this->captionHandle = 'caption' . StringHelper::randomString(6);
    $captionField = new PlainText(['name' => 'Caption', 'handle' => $this->captionHandle]);
    Craft::$app->getFields()->saveField($captionField);

    $assetFieldLayout = new FieldLayout(['type' => Asset::class]);
    $assetTab = new FieldLayoutTab(['layout' => $assetFieldLayout]);
    $assetTab->setElements([new CustomField($captionField)]);
    $assetFieldLayout->setTabs([$assetTab]);

    $this->volume = ElementFactory::createVolume(['fieldLayout' => $assetFieldLayout]);
});

// https://github.com/craftcms/feed-me/issues/676 - a feed's own `dataDelimiter` was ignored.
dataset('delimiters', [
    'the default delimiter' => ['-|-', []],
    'a per-feed delimiter' => [',', [1 => ['dataDelimiter' => ',']]],
]);

/**
 * Parses `$feedData` into a `matrix` field - see {@see matrixWithImages()}.
 */
function parseMatrixWithImages(array $feedData, string $altNode, string $captionNode, string $root = 'matrix'): mixed
{
    return matrixWithImages($feedData, $altNode, $captionNode, $root)->parseField();
}

/**
 * Returns the service for a `matrix` field whose `block` entry type has a `heading` Plain Text
 * field, from the `{$root}/heading` node, and an `images` Assets field, matched by ID from the
 * `{$root}/image` node. The assets' native `alt` is set from `$altNode` and their custom caption
 * from `$captionNode`. Its `textBlock` entry type has a `text` Plain Text field, from the
 * `{$root}/text` node.
 */
function matrixWithImages(array $feedData, string $altNode, string $captionNode, string $root = 'matrix'): Matrix
{
    $volume = test()->volume;

    $fieldLayout = new FieldLayout(['type' => Entry::class]);
    $tab = new FieldLayoutTab(['layout' => $fieldLayout]);
    $tab->setElements([
        new CustomField(new PlainText(['handle' => 'heading', 'uid' => StringHelper::UUID()])),
        new CustomField(new AssetsField([
            'handle' => 'images',
            'uid' => StringHelper::UUID(),
            'restrictLocation' => false,
            'defaultUploadLocationSource' => 'volume:' . $volume->uid,
            'sources' => ['volume:' . $volume->uid],
        ])),
    ]);
    $fieldLayout->setTabs([$tab]);

    $entryType = new EntryType(['id' => 1, 'handle' => 'block']);
    $entryType->setFieldLayout($fieldLayout);

    $textFieldLayout = new FieldLayout(['type' => Entry::class]);
    $textTab = new FieldLayoutTab(['layout' => $textFieldLayout]);
    $textTab->setElements([
        new CustomField(new PlainText(['handle' => 'text', 'uid' => StringHelper::UUID()])),
    ]);
    $textFieldLayout->setTabs([$textTab]);

    $textEntryType = new EntryType(['id' => 2, 'handle' => 'textBlock']);
    $textEntryType->setFieldLayout($textFieldLayout);

    $field = new MatrixField(['handle' => 'matrix']);
    (new ReflectionProperty(MatrixField::class, '_entryTypes'))->setValue($field, [$entryType, $textEntryType]);

    $service = new Matrix();
    $service->field = $field;
    $service->element = new Entry();
    $service->feed = ['id' => 1, 'siteId' => null, 'setEmptyValues' => false];
    $service->feedData = $feedData;
    $service->fieldInfo = [
        'blocks' => [
            'block' => [
                'fields' => [
                    'heading' => ['node' => "$root/heading", 'field' => PlainText::class],
                    'images' => [
                        'node' => "$root/image",
                        'field' => AssetsField::class,
                        'options' => ['match' => 'id'],
                        'nativeFields' => [
                            'alt' => ['node' => $altNode],
                        ],
                        'fields' => [
                            test()->captionHandle => ['node' => $captionNode, 'field' => PlainText::class],
                        ],
                    ],
                ],
            ],
            'textBlock' => [
                'fields' => [
                    'text' => ['node' => "$root/text", 'field' => PlainText::class],
                ],
            ],
        ],
    ];

    return $service;
}

function altOf(Asset $asset): ?string
{
    return Craft::$app->getElements()->getElementById($asset->id)->alt;
}

function captionOf(Asset $asset): ?string
{
    return Craft::$app->getElements()->getElementById($asset->id)->getFieldValue(test()->captionHandle);
}

it('skips the sub-fields of an image in a block that has none', function() {
    // A block whose data has no alt or caption node used to quietly get none, rather than
    // throwing a TypeError because the sub-field value it looks up in is null.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);

    $blocks = parseMatrixWithImages([
        'matrix/0/heading' => 'First heading',
        'matrix/0/image' => (string)$first->id,
        'matrix/0/alt' => 'First alt',
        'matrix/0/caption' => 'First caption',
        'matrix/1/heading' => 'Second heading',
        'matrix/1/image' => (string)$second->id,
    ], 'matrix/alt', 'matrix/caption');

    expect($blocks['new1']['fields']['heading'])->toBe('First heading');
    expect($blocks['new2']['fields']['heading'])->toBe('Second heading');
    expect(altOf($first))->toBe('First alt');
    expect(captionOf($first))->toBe('First caption');
    expect(altOf($second))->toBeNull();
    expect(captionOf($second))->toBeNull();
});

it('reads sub-fields mapped to nodes outside the blocks', function() {
    // A sub-field can be mapped to any node in the feed, not just one inside the block, and
    // every block's image gets it.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);

    $blocks = parseMatrixWithImages([
        'matrix/0/heading' => 'First heading',
        'matrix/0/image' => (string)$first->id,
        'matrix/1/heading' => 'Second heading',
        'matrix/1/image' => (string)$second->id,
        'credit' => 'Photo credit',
        'source' => 'Photo source',
    ], 'credit', 'source');

    expect($blocks['new1']['fields']['heading'])->toBe('First heading');
    expect($blocks['new2']['fields']['heading'])->toBe('Second heading');
    expect(altOf($first))->toBe('Photo credit');
    expect(captionOf($first))->toBe('Photo source');
    expect(altOf($second))->toBe('Photo credit');
    expect(captionOf($second))->toBe('Photo source');
});

it('gives each block its own sub-field values from delimited nodes outside the blocks', function(string $delimiter, array $feedOptions) {
    // Values are picked from the list by the block's index. Re-indexing each block to 0 for
    // its sub-fields made every block pick the first value.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);

    FeedOptions::override($feedOptions, fn() => parseMatrixWithImages([
        'matrix/0/heading' => 'First heading',
        'matrix/0/image' => (string)$first->id,
        'matrix/1/heading' => 'Second heading',
        'matrix/1/image' => (string)$second->id,
        'alts' => "First alt{$delimiter}Second alt",
        'captions' => "First caption{$delimiter}Second caption",
    ], 'alts', 'captions'));

    expect(altOf($first))->toBe('First alt');
    expect(captionOf($first))->toBe('First caption');
    expect(altOf($second))->toBe('Second alt');
    expect(captionOf($second))->toBe('Second caption');
})->with('delimiters');

it('gives every image in a single block the sub-fields mapped alongside them', function() {
    // A block that isn't in an array (e.g. a nested Matrix) has no block index in its paths,
    // so the images' own index is mistaken for one. Every image used to get the sub-fields,
    // rather than the second one throwing a TypeError.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);

    $blocks = parseMatrixWithImages([
        'matrix/heading' => 'Heading',
        'matrix/image/0' => (string)$first->id,
        'matrix/image/1' => (string)$second->id,
        'matrix/alt' => 'Shared alt',
        'matrix/caption' => 'Shared caption',
    ], 'matrix/alt', 'matrix/caption');

    expect($blocks['new1']['fields']['heading'])->toBe('Heading');
    expect(altOf($first))->toBe('Shared alt');
    expect(captionOf($first))->toBe('Shared caption');
    expect(altOf($second))->toBe('Shared alt');
    expect(captionOf($second))->toBe('Shared caption');
});

it('gives each image the sub-fields from its own block when blocks are of mixed types', function() {
    // Sub-field values are looked up by the block's index, but were fetched from every block
    // that has them. With a text block first, the image in block 1 got block 2's values, and
    // the image in block 2 got none.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);

    $blocks = parseMatrixWithImages([
        'matrix/0/text' => 'Some text',
        'matrix/1/heading' => 'First heading',
        'matrix/1/image' => (string)$first->id,
        'matrix/1/alt' => 'First alt',
        'matrix/1/caption' => 'First caption',
        'matrix/2/heading' => 'Second heading',
        'matrix/2/image' => (string)$second->id,
        'matrix/2/alt' => 'Second alt',
        'matrix/2/caption' => 'Second caption',
    ], 'matrix/alt', 'matrix/caption');

    expect($blocks['new1']['fields']['text'])->toBe('Some text');
    expect($blocks['new2']['fields']['heading'])->toBe('First heading');
    expect($blocks['new3']['fields']['heading'])->toBe('Second heading');
    expect(altOf($first))->toBe('First alt');
    expect(captionOf($first))->toBe('First caption');
    expect(altOf($second))->toBe('Second alt');
    expect(captionOf($second))->toBe('Second caption');
});

it('finds the blocks of a Matrix field with each block wrapped in its own node', function() {
    // e.g. XML like `<matrix><block>…<image/><image/></block></matrix>`, where
    // the images' index comes after the block index.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);
    $third = ElementFactory::createAsset($this->volume);

    $blocks = parseMatrixWithImages([
        'matrix/block/0/heading' => 'First heading',
        'matrix/block/0/image/0' => (string)$first->id,
        'matrix/block/0/image/1' => (string)$second->id,
        'matrix/block/0/alt' => 'First alt',
        'matrix/block/1/heading' => 'Second heading',
        'matrix/block/1/image/0' => (string)$third->id,
        'matrix/block/1/alt' => 'Second alt',
    ], 'matrix/block/alt', 'matrix/block/caption', 'matrix/block');

    expect($blocks)->toHaveCount(2);
    expect($blocks['new1']['fields']['heading'])->toBe('First heading');
    expect($blocks['new1']['fields']['images'])->toBe([$first->id, $second->id]);
    expect($blocks['new2']['fields']['heading'])->toBe('Second heading');
    expect($blocks['new2']['fields']['images'])->toBe([$third->id]);
    expect(altOf($first))->toBe('First alt');
    expect(altOf($third))->toBe('Second alt');
});

it('finds the blocks of a Matrix field with only images mapped, wrapped in their own node', function() {
    // Like the Images block in the "Importing into Matrix" guide, with a caption next to the
    // images. With nothing else mapped, the blocks' common path came out as `Matrix/MatrixBlock/Images`,
    // so the captions weren't seen as part of their blocks and every image got the first one.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);
    $third = ElementFactory::createAsset($this->volume);

    $service = matrixWithImages([
        'Matrix/MatrixBlock/0/Images/Image/0' => (string)$first->id,
        'Matrix/MatrixBlock/0/Images/Image/1' => (string)$second->id,
        'Matrix/MatrixBlock/0/Alt' => 'First alt',
        'Matrix/MatrixBlock/0/Caption' => 'First caption',
        'Matrix/MatrixBlock/1/Images/Image' => (string)$third->id,
        'Matrix/MatrixBlock/1/Alt' => 'Second alt',
        'Matrix/MatrixBlock/1/Caption' => 'Second caption',
    ], 'Matrix/MatrixBlock/Alt', 'Matrix/MatrixBlock/Caption', 'Matrix/MatrixBlock');

    // Only map the images
    unset($service->fieldInfo['blocks']['textBlock'], $service->fieldInfo['blocks']['block']['fields']['heading']);
    $service->fieldInfo['blocks']['block']['fields']['images']['node'] = 'Matrix/MatrixBlock/Images/Image';

    $blocks = $service->parseField();

    expect($blocks)->toHaveCount(2);
    expect($blocks['new1']['fields']['images'])->toBe([$first->id, $second->id]);
    expect($blocks['new2']['fields']['images'])->toBe([$third->id]);
    expect(altOf($first))->toBe('First alt');
    expect(captionOf($first))->toBe('First caption');
    expect(altOf($second))->toBe('First alt');
    expect(captionOf($second))->toBe('First caption');
    expect(altOf($third))->toBe('Second alt');
    expect(captionOf($third))->toBe('Second caption');
});

it('gives each block its own filename from a delimited node outside the blocks', function(string $delimiter, array $feedOptions) {
    // Filenames are picked from the list by the block's index. Re-indexing each block to 0 for
    // its sub-fields made every block pick the first filename.
    $first = ElementFactory::createAsset($this->volume);
    $second = ElementFactory::createAsset($this->volume);

    $service = matrixWithImages([
        'matrix/0/heading' => 'First heading',
        'matrix/0/image' => (string)$first->id,
        'matrix/1/heading' => 'Second heading',
        'matrix/1/image' => (string)$second->id,
        'filenames' => "first.jpg{$delimiter}second.jpg",
    ], 'matrix/alt', 'matrix/caption');
    $service->fieldInfo['blocks']['block']['fields']['images']['options'] += [
        'upload' => true,
        'conflict' => Asset::SCENARIO_INDEX,
        'filenameNode' => 'filenames',
    ];

    $filenames = [];
    $handler = function(AssetFilenameEvent $event) use (&$filenames) {
        $filenames[] = $event->filenames;
    };
    Event::on(Assets::class, Assets::EVENT_ASSET_FILENAME, $handler);

    try {
        FeedOptions::override($feedOptions, fn() => $service->parseField());
    } finally {
        Event::off(Assets::class, Assets::EVENT_ASSET_FILENAME, $handler);
    }

    expect($filenames)->toBe([['first.jpg'], ['second.jpg']]);
})->with('delimiters');
