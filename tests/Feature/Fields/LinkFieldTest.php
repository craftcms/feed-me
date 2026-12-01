<?php

namespace craft\feedme\tests\Feature\Fields;

use Craft;
use craft\elements\Asset as AssetElement;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry as EntryElement;
use craft\feedme\fields\ContentBlock;
use craft\feedme\fields\Link;
use craft\feedme\tests\Helpers\ElementFactory;
use craft\feedme\tests\Helpers\FieldServiceFactory;
use craft\fieldlayoutelements\CustomField;
use craft\fields\ContentBlock as ContentBlockField;
use craft\fields\Link as LinkField;
use craft\fields\PlainText;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\models\Volume;

/**
 * Returns a Link field service with `type` mapped to the `type` node, and the given element mappings.
 */
function linkService(LinkField $field, array $elements, array $feedData, ?int $siteId = null): Link
{
    /** @var Link $service */
    $service = FieldServiceFactory::create(Link::class, $field, ['id' => 1, 'siteId' => $siteId, 'updateSearchIndexes' => true, 'setEmptyValues' => false]);
    $service->fieldHandle = 'link';
    $service->fieldInfo = [
        'fields' => ['type' => ['node' => 'type']],
        'elements' => $elements,
    ];
    $service->feedData = $feedData;

    return $service;
}

/**
 * Returns the ID of the element a parsed link points to.
 */
function linkedElementId(?array $parsed): ?int
{
    preg_match('/^\{\w+:(\d+)(?:@\d+)?:url\}$/', (string)($parsed['value'] ?? ''), $match);

    return isset($match[1]) ? (int)$match[1] : null;
}

/**
 * Returns a Link field allowing assets in the given volume, matched by `$match` and uploaded from the `url` node.
 */
function assetLinkSetup(Volume $volume, string $match): array
{
    $field = new LinkField([
        'types' => ['url', 'asset'],
        'typeSettings' => ['asset' => ['sources' => ['volume:' . $volume->uid]]],
    ]);

    $elements = ['asset' => [
        'node' => 'identifier',
        'url' => ['node' => 'url'],
        'options' => ['match' => $match, 'upload' => '1', 'volume' => $volume->uid],
    ]];

    return [$field, $elements];
}

it('links to a matched element on the feed’s site', function() {
    // Given a bare element ID, Craft links to the element on the current site, which is the
    // primary site during an import, so elements that only exist on the feed's site weren't found.
    $sitesService = Craft::$app->getSites();
    $otherSite = new Site([
        'groupId' => $sitesService->getPrimarySite()->groupId,
        'name' => 'Other site',
        'handle' => 'otherSite' . StringHelper::randomString(6),
        'language' => 'en-US',
        'hasUrls' => true,
        'baseUrl' => 'https://other.test/',
    ]);
    $sitesService->saveSite($otherSite);
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);

    try {
        $section = ElementFactory::createSection([
            'siteSettings' => [$otherSite->id => new Section_SiteSettings([
                'siteId' => $otherSite->id,
                'hasUrls' => true,
                'uriFormat' => 'news/{slug}',
            ])],
        ]);

        $entry = new EntryElement([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => $otherSite->id,
            'title' => 'Only on the other site',
            'slug' => 'only-on-the-other-site',
        ]);
        Craft::$app->getElements()->saveElement($entry);

        $field = new LinkField(['types' => ['url', 'entry']]);
        $elements = ['entry' => ['node' => 'slug', 'options' => ['match' => 'slug']]];
        $parsed = linkService($field, $elements, ['type' => 'entry', 'slug' => 'only-on-the-other-site'], $otherSite->id)->parseField();

        expect($parsed['value'])->toBe("{entry:$entry->id@$otherSite->id:url}");
        expect($field->normalizeValue($parsed, null)->getElement()?->id)->toBe($entry->id);
    } finally {
        // Sites are cached in memory and stored in the project config, neither of which gets
        // rolled back with the DB transaction.
        $sitesService->deleteSite($otherSite);
        // The deleted site is only soft-deleted until the transaction is rolled back, so it would
        // still count towards the app's memoized "is multi-site" values.
        (function() {
            $this->_isMultiSite = false;
            $this->_isMultiSiteWithTrashed = false;
        })->call(Craft::$app);
    }
});

it('passes element nodes to a Link field in a Content Block field', function() {
    // Content Block fields only pass a sub-field the feed data for its mapped nodes, and didn't
    // include a Link field's element nodes, so it never received the element to link to.
    $entry = ElementFactory::createEntry(['slug' => 'linked-entry']);

    $fieldsService = Craft::$app->getFields();
    $linkField = new LinkField(['name' => 'Button', 'handle' => 'button' . StringHelper::randomString(6), 'types' => ['url', 'entry']]);
    $fieldsService->saveField($linkField);

    $layout = new FieldLayout(['type' => ContentBlockElement::class]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
    $tab->setElements([new CustomField($linkField)]);
    $layout->setTabs([$tab]);

    $blockField = new ContentBlockField(['name' => 'Block', 'handle' => 'block' . StringHelper::randomString(6)]);
    $blockField->setFieldLayout($layout);
    $fieldsService->saveField($blockField);

    $service = FieldServiceFactory::create(ContentBlock::class, $fieldsService->getFieldById($blockField->id), ['id' => 1, 'siteId' => null, 'setEmptyValues' => false]);
    $service->fieldInfo = [
        'fields' => [
            $linkField->handle => [
                'field' => LinkField::class,
                'fields' => ['type' => ['node' => 'block/button/type']],
                'elements' => ['entry' => ['node' => 'block/button/slug', 'options' => ['match' => 'slug']]],
            ],
        ],
    ];
    $service->feedData = ['block/button/type' => 'entry', 'block/button/slug' => 'linked-entry'];

    $parsed = $service->parseField();

    expect(linkedElementId($parsed['fields'][$linkField->handle] ?? null))->toBe($entry->id);
});

it('uploads a new file rather than taking over an asset with the same filename', function() {
    // Uploads reused any file with the same name in the folder, and then set the reused asset's
    // match field to the new identifier, so two links pointed at the first file, and it could no
    // longer be found by its own identifier.
    $importedId = new PlainText(['name' => 'Imported ID', 'handle' => 'importedId' . StringHelper::randomString(6)]);
    Craft::$app->getFields()->saveField($importedId);

    $layout = new FieldLayout(['type' => AssetElement::class]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
    $tab->setElements([new CustomField($importedId)]);
    $layout->setTabs([$tab]);
    $volume = ElementFactory::createVolume(['fieldLayout' => $layout]);

    $existing = ElementFactory::createAsset($volume, [
        'filename' => 'brochure.txt',
        'fieldValues' => [$importedId->handle => '100'],
    ]);

    // fetchRemoteImage() uses a file with the same name in Feed Me's temp folder instead of
    // downloading it, so the "remote" file doesn't need to exist.
    $tempFile = Craft::$app->getPath()->getTempPath() . '/feedme/brochure.txt';
    FileHelper::writeToFile($tempFile, 'second brochure');

    [$field, $elements] = assetLinkSetup($volume, $importedId->handle);
    $feedData = ['type' => 'asset', 'identifier' => '200', 'url' => 'https://example.com/other/brochure.txt'];

    try {
        $newId = linkedElementId(linkService($field, $elements, $feedData)->parseField());
    } finally {
        @unlink($tempFile);
    }

    expect($newId)->not->toBeNull()->not->toBe($existing->id);

    $new = AssetElement::find()->id($newId)->one();
    expect($new->getFilename())->not->toBe('brochure.txt');
    expect($new->getFieldValue($importedId->handle))->toBe('200');
    expect($new->getContents())->toBe('second brochure');

    $existing = AssetElement::find()->id($existing->id)->one();
    expect($existing->getFieldValue($importedId->handle))->toBe('100');
    expect($existing->getContents())->toBe('test asset content');

    // The next import finds the uploaded asset by its identifier rather than uploading it again
    expect(linkedElementId(linkService($field, $elements, $feedData)->parseField()))->toBe($newId);
    expect(AssetElement::find()->volumeId($volume->id)->count())->toEqual(2);
});

it('reuses a file with the same filename when the match field can’t be set on the upload', function() {
    // Without a field to identify the uploaded asset by, uploading a new file would add another
    // copy on every import, so the existing file is linked instead.
    $volume = ElementFactory::createVolume();
    $existing = ElementFactory::createAsset($volume);

    [$field, $elements] = assetLinkSetup($volume, 'title');
    $feedData = ['type' => 'asset', 'identifier' => 'Not a title', 'url' => 'https://example.com/' . $existing->getFilename()];

    expect(linkedElementId(linkService($field, $elements, $feedData)->parseField()))->toBe($existing->id);
    expect(AssetElement::find()->volumeId($volume->id)->count())->toEqual(1);
});
