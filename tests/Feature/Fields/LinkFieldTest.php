<?php

namespace craft\feedme\tests\Feature\Fields;

use Closure;
use Craft;
use craft\base\Element;
use craft\commerce\elements\Product as ProductElement;
use craft\commerce\elements\Variant as VariantElement;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\Plugin as Commerce;
use craft\elements\Asset as AssetElement;
use craft\elements\conditions\assets\AssetCondition;
use craft\elements\conditions\assets\VolumeConditionRule;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\conditions\entries\SectionConditionRule;
use craft\elements\conditions\SlugConditionRule;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry as EntryElement;
use craft\feedme\events\FeedProcessEvent;
use craft\feedme\fields\ContentBlock;
use craft\feedme\fields\Link;
use craft\feedme\helpers\DataHelper;
use craft\feedme\models\FeedModel;
use craft\feedme\Plugin;
use craft\feedme\services\Process;
use craft\feedme\tests\Helpers\ElementFactory;
use craft\feedme\tests\Helpers\FieldServiceFactory;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\ContentBlock as ContentBlockField;
use craft\fields\Link as LinkField;
use craft\fields\Matrix as MatrixField;
use craft\fields\PlainText;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\models\Volume;
use craft\services\ElementSources;
use craft\services\ProjectConfig;

beforeEach(function() {
    // Assets::getUserTemporaryUploadFolder() caches the folder in memory, but its row is rolled back
    // with each test's transaction
    (fn() => $this->_userTempFolders = [])->call(Craft::$app->getAssets());
    // Element sources are cached in memory too, so they'd include sections and volumes from earlier tests
    (fn() => $this->sources = [])->call(Craft::$app->getElementSources());
    Closure::bind(fn() => self::$sources = [], null, Element::class)();
});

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
 * Returns a volume whose assets have URLs, which Asset link types require.
 */
function volumeWithUrls(array $attributes = []): Volume
{
    $volume = ElementFactory::createVolume($attributes);
    $fs = $volume->getFs();
    $fs->hasUrls = true;
    $fs->url = 'https://example.com/files/';
    Craft::$app->getFs()->saveFilesystem($fs);

    return $volume;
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

/**
 * Runs a test with a second site, in the primary site's group.
 */
function withOtherSite(Closure $test): void
{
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
        $test($otherSite);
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
}

/**
 * Returns a Commerce product type with URLs, whose variants have the given fields.
 */
function productType(array $variantFields = []): ProductType
{
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $productType = new ProductType([
        'name' => 'Things',
        'handle' => 'things' . StringHelper::randomString(6),
        'hasVariantTitleField' => false,
        'variantTitleFormat' => '{sku}',
    ]);
    $productType->setSiteSettings([$siteId => new ProductTypeSite([
        'siteId' => $siteId,
        'hasUrls' => true,
        'uriFormat' => 'things/{slug}',
        'template' => 'things/_product',
    ])]);

    $layout = new FieldLayout(['type' => VariantElement::class]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
    $tab->setElements(array_map(fn($field) => new CustomField($field), $variantFields));
    $layout->setTabs([$tab]);
    $productType->getBehavior('variantFieldLayout')->setFieldLayout($layout);

    Commerce::getInstance()->getProductTypes()->saveProductType($productType);

    return $productType;
}

/**
 * Imports a row as a new Commerce product, with a variant mapped from `variants/sku` and `variants/price`.
 */
function importProduct(ProductType $productType, array $fieldMapping, array $row): void
{
    $feed = new FeedModel([
        'name' => 'Product feed',
        'feedUrl' => 'https://example.com/feed.json',
        'feedType' => 'json',
        'elementType' => ProductElement::class,
        'elementGroup' => [ProductElement::class => $productType->id],
        'passkey' => 'test',
        'fieldMapping' => [
            'title' => ['attribute' => true, 'node' => 'title', 'default' => ''],
            'variant-sku' => ['attribute' => true, 'node' => 'variants/sku', 'default' => ''],
            'variant-basePrice' => ['attribute' => true, 'node' => 'variants/price', 'default' => ''],
        ] + $fieldMapping,
        'fieldUnique' => ['title' => 1],
        'duplicateHandle' => ['add'],
        'updateSearchIndexes' => true,
    ]);

    $process = Plugin::$plugin->getProcess();
    $processedElementIds = [];
    $process->beforeProcessFeed($feed, [$row]);
    $settings = $process->getFeedSettings($feed, [$row]);
    $process->processFeed(0, $settings, $processedElementIds, $row);
    $process->afterProcessFeed($settings, $feed, $processedElementIds);
}

it('links to a matched element on the feed’s site', function() {
    // Given a bare element ID, Craft links to the element on the current site, which is the
    // primary site during an import, so elements that only exist on the feed's site weren't found.
    withOtherSite(function(Site $otherSite) {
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
    });
});

it('doesn’t link to an entry without a URL on the feed’s site', function() {
    // Entry link types allow sections with URLs on any site, but only entries with a URI, so an
    // entry without a URL on the feed's site would have linked to nothing.
    withOtherSite(function(Site $otherSite) {
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $section = ElementFactory::createSection([
            'siteSettings' => [
                $primarySiteId => new Section_SiteSettings(['siteId' => $primarySiteId, 'hasUrls' => true, 'uriFormat' => 'news/{slug}']),
                $otherSite->id => new Section_SiteSettings(['siteId' => $otherSite->id, 'hasUrls' => false]),
            ],
        ]);
        ElementFactory::createEntry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'slug' => 'no-url-here']);

        $field = new LinkField(['types' => ['url', 'entry']]);
        $elements = ['entry' => ['node' => 'slug', 'options' => ['match' => 'slug']]];
        $service = linkService($field, $elements, ['type' => 'entry', 'slug' => 'no-url-here'], $otherSite->id);
        $service->fieldInfo['fields']['value'] = ['node' => 'url'];
        $service->feedData['url'] = 'https://example.com/fallback';

        expect($service->parseField())->toBe(['value' => 'https://example.com/fallback', 'type' => 'url']);
    });
});

it('sets the match field of an uploaded asset on the feed’s site', function() {
    // The match field was set on the primary site, so with a field translated per site, the next
    // import into another site didn't find the asset and uploaded it again.
    withOtherSite(function(Site $otherSite) {
        $importedId = new PlainText([
            'name' => 'Imported ID',
            'handle' => 'importedId' . StringHelper::randomString(6),
            'translationMethod' => PlainText::TRANSLATION_METHOD_SITE,
        ]);
        Craft::$app->getFields()->saveField($importedId);

        $layout = new FieldLayout(['type' => AssetElement::class]);
        $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
        $tab->setElements([new CustomField($importedId)]);
        $layout->setTabs([$tab]);
        $volume = volumeWithUrls(['fieldLayout' => $layout]);

        $filename = 'brochure-' . StringHelper::randomString(6) . '.txt';
        $tempFile = Craft::$app->getPath()->getTempPath() . '/feedme/' . $filename;
        FileHelper::writeToFile($tempFile, 'brochure');

        [$field, $elements] = assetLinkSetup($volume, $importedId->handle);
        $feedData = ['type' => 'asset', 'identifier' => '500', 'url' => 'https://example.com/' . $filename];

        try {
            $assetId = linkedElementId(linkService($field, $elements, $feedData, $otherSite->id)->parseField());
            // The next import finds it rather than uploading it again
            expect(linkedElementId(linkService($field, $elements, $feedData, $otherSite->id)->parseField()))->toBe($assetId);
        } finally {
            @unlink($tempFile);
        }

        expect(AssetElement::find()->volumeId($volume->id)->count())->toEqual(1);
    });
});

it('passes element nodes to a Link field in a Content Block field', function() {
    // Content Block fields only pass a sub-field the feed data for its mapped nodes, and didn't
    // include a Link field's element nodes, so it never received the element to link to.
    // Entry link types only allow sections with URLs
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $section = ElementFactory::createSection([
        'siteSettings' => [$siteId => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => 'news/{slug}',
        ])],
    ]);
    $entry = ElementFactory::createEntry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'slug' => 'linked-entry']);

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

it('passes nodes to a Link field in a Matrix field in a Content Block field', function() {
    // Content Block fields only collected the nodes mapped directly to a Matrix field's sub-fields,
    // so a Link field in it didn't receive any of its nodes.
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $section = ElementFactory::createSection([
        'siteSettings' => [$siteId => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => 'news/{slug}',
        ])],
    ]);
    $entry = ElementFactory::createEntry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'slug' => 'linked-entry']);

    $fieldsService = Craft::$app->getFields();
    $linkField = new LinkField(['name' => 'Button', 'handle' => 'button' . StringHelper::randomString(6), 'types' => ['url', 'entry']]);
    $fieldsService->saveField($linkField);

    $blockType = new EntryType(['name' => 'Block', 'handle' => 'block' . StringHelper::randomString(6), 'hasTitleField' => false, 'titleFormat' => 'Block']);
    $blockLayout = new FieldLayout(['type' => EntryElement::class]);
    $tab = new FieldLayoutTab(['layout' => $blockLayout, 'name' => 'Content']);
    $tab->setElements([new CustomField($linkField)]);
    $blockLayout->setTabs([$tab]);
    $blockType->setFieldLayout($blockLayout);
    Craft::$app->getEntries()->saveEntryType($blockType);

    $matrixField = new MatrixField(['name' => 'Blocks', 'handle' => 'blocks' . StringHelper::randomString(6)]);
    $matrixField->setEntryTypes([$blockType]);
    $fieldsService->saveField($matrixField);

    $layout = new FieldLayout(['type' => ContentBlockElement::class]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
    $tab->setElements([new CustomField($matrixField)]);
    $layout->setTabs([$tab]);

    $blockField = new ContentBlockField(['name' => 'Block', 'handle' => 'block' . StringHelper::randomString(6)]);
    $blockField->setFieldLayout($layout);
    $fieldsService->saveField($blockField);

    $service = FieldServiceFactory::create(ContentBlock::class, $fieldsService->getFieldById($blockField->id), ['id' => 1, 'siteId' => null, 'setEmptyValues' => false]);
    $service->fieldInfo = [
        'fields' => [
            $matrixField->handle => [
                'field' => MatrixField::class,
                'blocks' => [
                    $blockType->handle => [
                        'fields' => [
                            $linkField->handle => [
                                'field' => LinkField::class,
                                'fields' => ['type' => ['node' => 'block/blocks/type']],
                                'elements' => ['entry' => ['node' => 'block/blocks/slug', 'options' => ['match' => 'slug']]],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];
    $service->feedData = ['block/blocks/0/type' => 'entry', 'block/blocks/0/slug' => 'linked-entry'];

    $blocks = $service->parseField()['fields'][$matrixField->handle] ?? [];

    expect(linkedElementId(reset($blocks)['fields'][$linkField->handle] ?? null))->toBe($entry->id);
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
    $volume = volumeWithUrls(['fieldLayout' => $layout]);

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
    $volume = volumeWithUrls();
    $existing = ElementFactory::createAsset($volume);

    [$field, $elements] = assetLinkSetup($volume, 'title');
    $feedData = ['type' => 'asset', 'identifier' => 'Not a title', 'url' => 'https://example.com/' . $existing->getFilename()];

    expect(linkedElementId(linkService($field, $elements, $feedData)->parseField()))->toBe($existing->id);
    expect(AssetElement::find()->volumeId($volume->id)->count())->toEqual(1);
});

it('uploads to the temporary upload folder for a new element, and moves the asset once it’s saved', function() {
    // A dynamic folder path like `{slug}` can't be rendered for a new element whose slug is only
    // generated when it's saved, so linked assets weren't uploaded on its first import.
    $importedId = new PlainText(['name' => 'Imported ID', 'handle' => 'importedId' . StringHelper::randomString(6)]);
    Craft::$app->getFields()->saveField($importedId);

    $layout = new FieldLayout(['type' => AssetElement::class]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
    $tab->setElements([new CustomField($importedId)]);
    $layout->setTabs([$tab]);
    $volume = volumeWithUrls(['fieldLayout' => $layout]);

    $section = ElementFactory::createSection();
    $entry = new EntryElement([
        'sectionId' => $section->id,
        'typeId' => $section->getEntryTypes()[0]->id,
        'title' => 'Summer Festival',
    ]);

    $filename = 'program-' . StringHelper::randomString(6) . '.txt';
    $tempFile = Craft::$app->getPath()->getTempPath() . '/feedme/' . $filename;
    FileHelper::writeToFile($tempFile, 'program');

    [$field, $elements] = assetLinkSetup($volume, $importedId->handle);
    $elements['asset']['options']['folderPath'] = 'downloads/{slug}';
    $service = linkService($field, $elements, ['type' => 'asset', 'identifier' => '300', 'url' => 'https://example.com/' . $filename]);
    $service->element = $entry;

    try {
        $assetId = linkedElementId($service->parseField());
    } finally {
        @unlink($tempFile);
    }

    expect($assetId)->not->toBeNull();
    expect(AssetElement::find()->id($assetId)->one()->volumeId)->toBeNull();

    // What Process::processFeed() does once the element is saved
    Craft::$app->getElements()->saveElement($entry);
    Plugin::$plugin->getProcess()->trigger(Process::EVENT_STEP_AFTER_ELEMENT_SAVE, new FeedProcessEvent([
        'feed' => $service->feed + ['elementType' => EntryElement::class],
        'element' => $entry,
    ]));

    $asset = AssetElement::find()->id($assetId)->one();
    expect($asset->volumeId)->toBe($volume->id);
    expect($asset->getFolder()->path)->toBe('downloads/summer-festival/');
    expect($asset->getFieldValue($importedId->handle))->toBe('300');
});

it('doesn’t upload when the folder path can’t be rendered for an existing element', function() {
    $volume = volumeWithUrls();
    $entry = ElementFactory::createEntry();

    [$field, $elements] = assetLinkSetup($volume, 'title');
    $elements['asset']['options']['folderPath'] = 'downloads/{notAnAttribute}';
    $service = linkService($field, $elements, ['type' => 'asset', 'identifier' => 'Missing', 'url' => 'https://example.com/missing.txt']);
    $service->element = $entry;

    expect($service->parseField())->toBeNull();
    expect(AssetElement::find()->volumeId(':empty:')->filename('missing.txt')->exists())->toBeFalse();
});

it('moves assets uploaded for a Link field in a Matrix field once the new owner is saved', function() {
    // Link fields in Matrix fields are parsed against the owner element, so the assets are moved
    // once Feed Me saves the owner.
    $fieldsService = Craft::$app->getFields();
    $importedId = new PlainText(['name' => 'Imported ID', 'handle' => 'importedId' . StringHelper::randomString(6)]);
    $fieldsService->saveField($importedId);

    $assetLayout = new FieldLayout(['type' => AssetElement::class]);
    $tab = new FieldLayoutTab(['layout' => $assetLayout, 'name' => 'Content']);
    $tab->setElements([new CustomField($importedId)]);
    $assetLayout->setTabs([$tab]);
    $volume = volumeWithUrls(['fieldLayout' => $assetLayout]);

    [$linkField, $elements] = assetLinkSetup($volume, $importedId->handle);
    $linkField->name = 'Button';
    $linkField->handle = 'button' . StringHelper::randomString(6);
    $fieldsService->saveField($linkField);
    $elements['asset']['node'] = 'blocks/fileId';
    $elements['asset']['url']['node'] = 'blocks/fileUrl';
    $elements['asset']['options']['folderPath'] = 'downloads/{slug}';

    $blockType = new EntryType(['name' => 'Block', 'handle' => 'block' . StringHelper::randomString(6), 'hasTitleField' => false, 'titleFormat' => 'Block']);
    $blockLayout = new FieldLayout(['type' => EntryElement::class]);
    $tab = new FieldLayoutTab(['layout' => $blockLayout, 'name' => 'Content']);
    $tab->setElements([new CustomField($linkField)]);
    $blockLayout->setTabs([$tab]);
    $blockType->setFieldLayout($blockLayout);
    Craft::$app->getEntries()->saveEntryType($blockType);

    $matrixField = new MatrixField(['name' => 'Blocks', 'handle' => 'blocks' . StringHelper::randomString(6)]);
    $matrixField->setEntryTypes([$blockType]);
    $fieldsService->saveField($matrixField);

    $section = ElementFactory::createSection();
    $entryType = $section->getEntryTypes()[0];
    $entryType->getFieldLayout()->getTabs()[0]->setElements([new EntryTitleField(), new CustomField($matrixField)]);
    Craft::$app->getEntries()->saveEntryType($entryType);

    $files = ['handbook-' . StringHelper::randomString(6) . '.txt', 'map-' . StringHelper::randomString(6) . '.txt'];
    $tempPath = Craft::$app->getPath()->getTempPath() . '/feedme/';
    foreach ($files as $filename) {
        FileHelper::writeToFile($tempPath . $filename, $filename);
    }

    $feed = new FeedModel([
        'name' => 'Link test feed',
        'feedUrl' => 'https://example.com/feed.json',
        'feedType' => 'json',
        'elementType' => EntryElement::class,
        'elementGroup' => [EntryElement::class => ['section' => $section->id, 'entryType' => $entryType->id]],
        'passkey' => 'test',
        'fieldMapping' => [
            'title' => ['attribute' => true, 'node' => 'title', 'default' => ''],
            $matrixField->handle => [
                'field' => MatrixField::class,
                'blocks' => [
                    $blockType->handle => [
                        'fields' => [
                            $linkField->handle => [
                                'field' => LinkField::class,
                                'fields' => ['type' => ['node' => 'blocks/type']],
                                'elements' => $elements,
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'fieldUnique' => ['title' => 1],
        'duplicateHandle' => ['add'],
        'updateSearchIndexes' => true,
    ]);

    $rows = [[
        'title' => 'Summer Festival',
        'blocks/0/type' => 'asset',
        'blocks/0/fileId' => '401',
        'blocks/0/fileUrl' => 'https://example.com/' . $files[0],
        'blocks/1/type' => 'asset',
        'blocks/1/fileId' => '402',
        'blocks/1/fileUrl' => 'https://example.com/' . $files[1],
    ]];

    $process = Plugin::$plugin->getProcess();
    $processedElementIds = [];

    try {
        $process->beforeProcessFeed($feed, $rows);
        $settings = $process->getFeedSettings($feed, $rows);
        $process->processFeed(0, $settings, $processedElementIds, $rows[0]);
        $process->afterProcessFeed($settings, $feed, $processedElementIds);
    } finally {
        foreach ($files as $filename) {
            @unlink($tempPath . $filename);
        }
    }

    $owner = EntryElement::find()->sectionId($section->id)->slug('summer-festival')->status(null)->one();
    $blocks = $owner->getFieldValue($matrixField->handle)->status(null)->all();
    expect($blocks)->toHaveCount(2);

    foreach ($blocks as $i => $block) {
        $link = $block->getFieldValue($linkField->handle);
        expect($link)->not->toBeNull();

        // Fetch the asset again, since link types cache the elements they've fetched
        $asset = AssetElement::find()->id($link->getElement()->id)->status(null)->one();
        expect($asset->volumeId)->toBe($volume->id);
        expect($asset->getFolder()->path)->toBe('downloads/summer-festival/');
        expect($asset->getFilename())->toBe($files[$i]);
        expect($asset->getFieldValue($importedId->handle))->toBe((string)(401 + $i));
    }
});

it('only matches and uploads file kinds the link type allows', function() {
    $volume = volumeWithUrls();
    $text = ElementFactory::createAsset($volume);

    $field = new LinkField([
        'types' => ['url', 'asset'],
        'typeSettings' => ['asset' => ['sources' => ['volume:' . $volume->uid], 'allowedKinds' => ['image']]],
    ]);

    $elements = ['asset' => [
        'node' => 'identifier',
        'url' => ['node' => 'url'],
        'options' => ['match' => 'filename', 'upload' => '1', 'volume' => $volume->uid],
    ]];

    $parsed = linkService($field, $elements, [
        'type' => 'asset',
        'identifier' => $text->getFilename(),
        'url' => 'https://example.com/' . $text->getFilename(),
    ])->parseField();

    expect($parsed)->toBeNull();
    expect(AssetElement::find()->volumeId($volume->id)->count())->toEqual(1);
});

it('doesn’t upload to a volume the link type no longer allows', function() {
    $oldVolume = volumeWithUrls();
    $allowedVolume = volumeWithUrls();

    // The mapping still has the volume the link type used to allow
    [$field, $elements] = assetLinkSetup($allowedVolume, 'title');
    $elements['asset']['options']['volume'] = $oldVolume->uid;

    $filename = 'brochure-' . StringHelper::randomString(6) . '.txt';
    $tempFile = Craft::$app->getPath()->getTempPath() . '/feedme/' . $filename;
    FileHelper::writeToFile($tempFile, 'brochure');

    try {
        $assetId = linkedElementId(linkService($field, $elements, [
            'type' => 'asset',
            'identifier' => 'Brochure',
            'url' => 'https://example.com/' . $filename,
        ])->parseField());
    } finally {
        @unlink($tempFile);
    }

    expect(AssetElement::find()->id($assetId)->one()?->volumeId)->toBe($allowedVolume->id);
    expect(AssetElement::find()->volumeId($oldVolume->id)->count())->toEqual(0);
});

it('doesn’t match or upload when none of the link type’s sources exist', function() {
    $volume = volumeWithUrls();
    $asset = ElementFactory::createAsset($volume);

    // The link type's only volume has been deleted
    [, $elements] = assetLinkSetup($volume, 'filename');
    $field = new LinkField([
        'types' => ['url', 'asset'],
        'typeSettings' => ['asset' => ['sources' => ['volume:' . StringHelper::UUID()]]],
    ]);

    $parsed = linkService($field, $elements, [
        'type' => 'asset',
        'identifier' => $asset->getFilename(),
        'url' => 'https://example.com/' . $asset->getFilename(),
    ])->parseField();

    expect($parsed)->toBeNull();
    expect(AssetElement::find()->count())->toEqual(1);
});

it('doesn’t match or upload in a selected volume without URLs', function() {
    // Craft's Asset link type only offers volumes with URLs, but a selected volume could lose them
    $volume = ElementFactory::createVolume();
    $asset = ElementFactory::createAsset($volume);
    [$field, $elements] = assetLinkSetup($volume, 'filename');

    $parsed = linkService($field, $elements, [
        'type' => 'asset',
        'identifier' => $asset->getFilename(),
        'url' => 'https://example.com/' . $asset->getFilename(),
    ])->parseField();

    expect($parsed)->toBeNull();
    expect(AssetElement::find()->count())->toEqual(1);
});

it('only matches entries in a custom source the link type allows', function() {
    // Custom sources couldn't be narrowed down to sections, so every section was searched
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $createSection = fn() => ElementFactory::createSection([
        'siteSettings' => [$siteId => new Section_SiteSettings(['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => 'news/{slug}'])],
    ]);
    $otherSection = $createSection();
    $allowedSection = $createSection();
    ElementFactory::createEntry(['sectionId' => $otherSection->id, 'typeId' => $otherSection->getEntryTypes()[0]->id, 'slug' => 'elsewhere']);
    $allowed = ElementFactory::createEntry(['sectionId' => $allowedSection->id, 'typeId' => $allowedSection->getEntryTypes()[0]->id, 'slug' => 'allowed']);

    $sourceKey = 'custom:' . StringHelper::UUID();
    $slugSourceKey = 'custom:' . StringHelper::UUID();
    $configPath = ProjectConfig::PATH_ELEMENT_SOURCES . '.' . EntryElement::class;
    $customSource = fn(string $key, array $rule) => [
        'type' => ElementSources::TYPE_CUSTOM,
        'key' => $key,
        'label' => $key,
        'condition' => ['class' => EntryCondition::class, 'elementType' => EntryElement::class, 'conditionRules' => [$rule]],
    ];
    Craft::$app->getProjectConfig()->set($configPath, [
        $customSource($sourceKey, ['class' => SectionConditionRule::class, 'operator' => 'in', 'values' => [$allowedSection->uid]]),
        $customSource($slugSourceKey, ['class' => SlugConditionRule::class, 'operator' => '=', 'value' => 'allowed']),
    ]);
    (fn() => $this->sources = [])->call(Craft::$app->getElementSources());

    try {
        $field = new LinkField(['types' => ['url', 'entry'], 'typeSettings' => ['entry' => ['sources' => [$sourceKey]]]]);
        $elements = ['entry' => ['node' => 'slug', 'options' => ['match' => 'slug']]];

        expect(linkService($field, $elements, ['type' => 'entry', 'slug' => 'elsewhere'])->parseField())->toBeNull();
        expect(linkedElementId(linkService($field, $elements, ['type' => 'entry', 'slug' => 'allowed'])->parseField()))->toBe($allowed->id);

        // The source's condition doesn't replace what the element is matched by
        $field = new LinkField(['types' => ['url', 'entry'], 'typeSettings' => ['entry' => ['sources' => [$slugSourceKey]]]]);
        expect(linkService($field, $elements, ['type' => 'entry', 'slug' => 'elsewhere'])->parseField())->toBeNull();
    } finally {
        // The project config isn't rolled back with the DB transaction
        Craft::$app->getProjectConfig()->remove($configPath);
    }
});

it('doesn’t link to an asset without a URL in a custom source', function() {
    // Volumes without URLs were only left out of a link type's regular sources
    $volume = ElementFactory::createVolume();
    $asset = ElementFactory::createAsset($volume);

    $sourceKey = 'custom:' . StringHelper::UUID();
    $configPath = ProjectConfig::PATH_ELEMENT_SOURCES . '.' . AssetElement::class;
    Craft::$app->getProjectConfig()->set($configPath, [[
        'type' => ElementSources::TYPE_CUSTOM,
        'key' => $sourceKey,
        'label' => 'No URLs',
        'condition' => [
            'class' => AssetCondition::class,
            'elementType' => AssetElement::class,
            'conditionRules' => [['class' => VolumeConditionRule::class, 'operator' => 'in', 'values' => [$volume->uid]]],
        ],
    ]]);
    (fn() => $this->sources = [])->call(Craft::$app->getElementSources());

    try {
        $field = new LinkField(['types' => ['url', 'asset'], 'typeSettings' => ['asset' => ['sources' => [$sourceKey]]]]);
        $service = linkService($field, ['asset' => ['node' => 'identifier', 'options' => ['match' => 'filename']]], [
            'type' => 'asset',
            'identifier' => $asset->getFilename(),
            'url' => 'https://example.com/fallback',
        ]);
        $service->fieldInfo['fields']['value'] = ['node' => 'url'];

        expect($service->parseField())->toBe(['value' => 'https://example.com/fallback', 'type' => 'url']);
    } finally {
        Craft::$app->getProjectConfig()->remove($configPath);
    }
});

it('imports a Link field on a Commerce variant', function() {
    // Variants only collected the data for a field's own node, and a Link field has none
    $linkField = new LinkField(['name' => 'Button', 'handle' => 'button' . StringHelper::randomString(6), 'types' => ['url']]);
    Craft::$app->getFields()->saveField($linkField);

    importProduct(productType([$linkField]), [
        'variant-' . $linkField->handle => [
            'field' => LinkField::class,
            'fields' => ['type' => ['node' => 'variants/type'], 'value' => ['node' => 'variants/value']],
        ],
    ], [
        'title' => 'Thing',
        'variants/0/sku' => 'THING-1',
        'variants/0/price' => '10',
        'variants/0/type' => 'url',
        'variants/0/value' => 'https://example.com/a',
    ]);

    $variant = VariantElement::find()->sku('THING-1')->status(null)->one();
    expect($variant->getFieldValue($linkField->handle)?->getUrl())->toBe('https://example.com/a');
});

it('moves assets uploaded for a Link field on a new Commerce variant once it’s saved', function() {
    // Feed Me only reports saving the product, so assets uploaded for its new variants stayed in
    // the temporary upload folder, without the field they're matched by
    $importedId = new PlainText(['name' => 'Imported ID', 'handle' => 'importedId' . StringHelper::randomString(6)]);
    Craft::$app->getFields()->saveField($importedId);

    $assetLayout = new FieldLayout(['type' => AssetElement::class]);
    $tab = new FieldLayoutTab(['layout' => $assetLayout, 'name' => 'Content']);
    $tab->setElements([new CustomField($importedId)]);
    $assetLayout->setTabs([$tab]);
    $volume = volumeWithUrls(['fieldLayout' => $assetLayout]);

    [$linkField, $elements] = assetLinkSetup($volume, $importedId->handle);
    $linkField->name = 'Manual';
    $linkField->handle = 'manual' . StringHelper::randomString(6);
    Craft::$app->getFields()->saveField($linkField);
    $elements['asset']['node'] = 'variants/fileId';
    $elements['asset']['url']['node'] = 'variants/fileUrl';
    $elements['asset']['options']['folderPath'] = 'downloads/{id}';

    $filename = 'manual-' . StringHelper::randomString(6) . '.txt';
    $tempFile = Craft::$app->getPath()->getTempPath() . '/feedme/' . $filename;
    FileHelper::writeToFile($tempFile, 'manual');

    try {
        importProduct(productType([$linkField]), [
            'variant-' . $linkField->handle => [
                'field' => LinkField::class,
                'fields' => ['type' => ['node' => 'variants/type']],
                'elements' => $elements,
            ],
        ], [
            'title' => 'Thing',
            'variants/0/sku' => 'THING-2',
            'variants/0/price' => '10',
            'variants/0/type' => 'asset',
            'variants/0/fileId' => '700',
            'variants/0/fileUrl' => 'https://example.com/' . $filename,
        ]);
    } finally {
        @unlink($tempFile);
    }

    $variant = VariantElement::find()->sku('THING-2')->status(null)->one();
    $asset = AssetElement::find()->id($variant->getFieldValue($linkField->handle)?->getElement()?->id)->status(null)->one();
    expect($asset?->volumeId)->toBe($volume->id);
    expect($asset->getFolder()->path)->toBe("downloads/$variant->id/");
    expect($asset->getFieldValue($importedId->handle))->toBe('700');
});

it('only matches products of the product types a link type allows', function() {
    // Product link types' sources weren't applied, so a product of any type could be linked
    $createProduct = function(ProductType $productType, string $title) {
        $product = new ProductElement(['typeId' => $productType->id, 'title' => $title]);
        $product->setVariants([new VariantElement(['sku' => StringHelper::randomString(8), 'basePrice' => 10])]);
        Craft::$app->getElements()->saveElement($product);

        return $product;
    };
    $otherType = productType();
    $allowedType = productType();
    $createProduct($otherType, 'Elsewhere');
    $allowed = $createProduct($allowedType, 'Allowed');

    $field = new LinkField([
        'types' => ['url', 'product'],
        'typeSettings' => ['product' => ['sources' => ['productType:' . $allowedType->uid]]],
    ]);
    $elements = ['product' => ['node' => 'title', 'options' => ['match' => 'title']]];

    expect(linkService($field, $elements, ['type' => 'product', 'title' => 'Elsewhere'])->parseField())->toBeNull();
    expect(linkedElementId(linkService($field, $elements, ['type' => 'product', 'title' => 'Allowed'])->parseField()))->toBe($allowed->id);
});

it('uses the mapped value as is when the element identifier is empty', function() {
    $entry = ElementFactory::createEntry();
    $field = new LinkField(['types' => ['url', 'entry']]);
    $service = linkService($field, ['entry' => ['node' => 'slug', 'options' => ['match' => 'slug']]], ['type' => 'entry', 'slug' => '']);

    // So an empty value clears the link when empty values are set
    expect($service->parseField())->toBe(['type' => 'entry']);

    // A value mapped alongside, like an element ID, still links
    $service->fieldInfo['fields']['value'] = ['node' => 'value'];
    $service->feedData['value'] = (string)$entry->id;
    $parsed = $service->parseField();
    expect($parsed['type'])->toBe('entry');
    expect(linkedElementId($parsed))->toBe($entry->id);
});

/**
 * Imports a Link field value into an entry, then parses it again as on a second import.
 */
function reimportLink(string $feedValue, array $fieldInfo): bool
{
    $field = new LinkField([
        'name' => 'Link',
        'handle' => 'link' . StringHelper::randomString(6),
        'types' => ['url', 'email'],
    ]);
    Craft::$app->getFields()->saveField($field);

    $section = ElementFactory::createSection();
    $entryType = $section->getEntryTypes()[0];
    $fieldLayout = $entryType->getFieldLayout();
    $tab = $fieldLayout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($field)]);
    Craft::$app->getEntries()->saveEntryType($entryType);

    $entry = ElementFactory::createEntry(['sectionId' => $section->id, 'typeId' => $entryType->id]);
    $handle = $field->handle;

    $parse = function(EntryElement $entry) use ($handle, $feedValue, $fieldInfo) {
        $service = FieldServiceFactory::create(Link::class, $entry->getFieldLayout()->getFieldByHandle($handle), ['id' => 1, 'siteId' => null, 'setEmptyValues' => false]);
        $service->element = $entry;
        $service->fieldInfo = $fieldInfo;
        $service->feedData = ['link' => $feedValue];

        return $service->parseField();
    };

    $entry->setFieldValue($handle, $parse($entry));
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    $entry = EntryElement::find()->id($entry->id)->one();

    return DataHelper::compareElementContent([$handle => $parse($entry)], $entry);
}

it('treats an unchanged link as unchanged on re-import', function(string $feedValue, array $fieldInfo) {
    // Entries with a Link field were saved again on every import, because the parsed value
    // never matched the stored one. https://github.com/craftcms/feed-me/issues/1798
    expect(reimportLink($feedValue, $fieldInfo))->toBeTrue();
})->with([
    'legacy mapping' => ['https://example.com', ['node' => 'link']],
    'legacy mapping without a scheme' => ['www.example.com', ['node' => 'link']],
    'legacy mapping with an email' => ['mailto:person@example.com', ['node' => 'link']],
    'sub-field mapping' => ['https://example.com', ['node' => 'link', 'fields' => ['value' => ['node' => 'link']]]],
    'sub-field mapping without a scheme' => ['www.example.com', ['node' => 'link', 'fields' => ['value' => ['node' => 'link']]]],
]);
