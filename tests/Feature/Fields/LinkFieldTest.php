<?php

namespace craft\feedme\tests\Feature\Fields;

use Craft;
use craft\elements\Entry;
use craft\feedme\fields\Link;
use craft\feedme\helpers\DataHelper;
use craft\feedme\tests\Helpers\ElementFactory;
use craft\feedme\tests\Helpers\FieldServiceFactory;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Link as LinkField;
use craft\helpers\StringHelper;

beforeEach(function() {
    $this->field = new LinkField([
        'name' => 'Link',
        'handle' => 'link' . StringHelper::randomString(6),
        'types' => ['url', 'email'],
    ]);
    Craft::$app->getFields()->saveField($this->field);

    $section = ElementFactory::createSection();
    $entryType = $section->getEntryTypes()[0];
    $fieldLayout = $entryType->getFieldLayout();
    $tab = $fieldLayout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($this->field)]);
    Craft::$app->getEntries()->saveEntryType($entryType);

    $this->entry = ElementFactory::createEntry(['sectionId' => $section->id, 'typeId' => $entryType->id]);
});

/**
 * Imports `$feedValue` into the entry's Link field, then parses it again the way a second run
 * of the same import would, and returns whether Feed Me sees the entry as unchanged.
 */
function reimportLink(string $feedValue, array $fieldInfo): bool
{
    $test = test();
    $handle = $test->field->handle;

    $parse = function(Entry $entry) use ($handle, $feedValue, $fieldInfo) {
        $service = FieldServiceFactory::create(Link::class, $entry->getFieldLayout()->getFieldByHandle($handle), ['id' => 1, 'siteId' => null, 'setEmptyValues' => false]);
        $service->element = $entry;
        $service->fieldInfo = $fieldInfo;
        $service->feedData = ['link' => $feedValue];

        return $service->parseField();
    };

    $test->entry->setFieldValue($handle, $parse($test->entry));
    expect(Craft::$app->getElements()->saveElement($test->entry))->toBeTrue();
    $entry = Entry::find()->id($test->entry->id)->one();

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
