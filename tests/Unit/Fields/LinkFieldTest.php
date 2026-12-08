<?php

namespace craft\feedme\tests\Unit\Fields;

use craft\feedme\fields\Link;
use craft\feedme\Plugin;
use craft\feedme\tests\Helpers\FieldServiceFactory;
use craft\fields\Link as LinkField;

beforeEach(function() {
    $this->service = FieldServiceFactory::create(Link::class, new LinkField(), ['id' => 1, 'siteId' => null, 'setEmptyValues' => false]);
});

afterEach(function() {
    Plugin::$plugin->getSettings()->parseTwig = false;
});

test('legacy mapping returns serialized link data', function() {
    // A flat mapping saved before Link fields had sub-field mappings is still supported,
    // and returns the normalized, serialized value so DataHelper::compareElementContent()
    // matches what Craft stores on the element.
    $this->service->fieldInfo = ['node' => 'link'];
    $this->service->feedData = ['link' => 'https://example.com'];

    expect($this->service->parseField())->toBe([
        'value' => 'https://example.com',
        'type' => 'url',
    ]);
});

test('legacy mapping normalizes url without scheme', function() {
    $this->service->fieldInfo = ['node' => 'link'];
    $this->service->feedData = ['link' => 'www.example.com'];

    expect($this->service->parseField())->toBe([
        'value' => 'https://www.example.com',
        'type' => 'url',
    ]);
});

test('legacy mapping keeps the auto-detected link type', function() {
    // The legacy value is a plain string, so its type is detected from the value itself
    // rather than defaulting to `url`.
    $this->service->fieldInfo = ['node' => 'link'];
    $this->service->feedData = ['link' => 'mailto:person@example.com'];

    expect($this->service->parseField())->toBe([
        'value' => 'mailto:person@example.com',
        'type' => 'email',
    ]);
});

test('legacy mapping returns Twig shorthand as a string when parseTwig is enabled', function() {
    // Process only renders Twig shorthand in string values, after every field is parsed.
    Plugin::$plugin->getSettings()->parseTwig = true;
    $this->service->fieldInfo = ['node' => 'link'];
    $this->service->feedData = ['link' => 'https://example.com/{slug}'];

    expect($this->service->parseField())->toBe('https://example.com/{slug}');
});

test('legacy mapping normalizes braces when parseTwig is disabled', function() {
    $this->service->fieldInfo = ['node' => 'link'];
    $this->service->feedData = ['link' => 'https://example.com/{slug}'];

    expect($this->service->parseField())->toBe([
        'value' => 'https://example.com/{slug}',
        'type' => 'url',
    ]);
});

test('legacy mapping returns null for empty string when setEmptyValues is disabled', function() {
    $this->service->fieldInfo = ['node' => 'link'];
    $this->service->feedData = ['link' => ''];

    expect($this->service->parseField())->toBeNull();
});

test('legacy mapping returns an empty string for empty values when setEmptyValues is enabled', function(string $value) {
    // `Process` skips fields that parse to null, so an empty string is needed to clear the link.
    $this->service->feed['setEmptyValues'] = true;
    $this->service->fieldInfo = ['node' => 'link', 'default' => ''];
    $this->service->feedData = ['link' => $value];

    expect($this->service->parseField())->toBe('');
})->with(['empty' => '', 'whitespace' => '   ']);

test('legacy mapping returns null for whitespace when setEmptyValues is disabled', function() {
    $this->service->fieldInfo = ['node' => 'link'];
    $this->service->feedData = ['link' => '   '];

    expect($this->service->parseField())->toBeNull();
});

test('sub-field mapping returns an empty string for an empty value when setEmptyValues is enabled', function() {
    // `Process` skips fields that parse to null, so an empty string is needed to clear the link.
    $this->service->feed['setEmptyValues'] = true;
    $this->service->fieldInfo = [
        'node' => 'link',
        'fields' => [
            'value' => ['node' => 'linkValue', 'default' => ''],
        ],
    ];
    $this->service->feedData = ['linkValue' => ''];

    expect($this->service->parseField())->toBe('');
});

test('sub-field mapping without a value returns null when setEmptyValues is disabled', function() {
    // A label on its own isn't a link, and shouldn't clear the existing one.
    $this->service->field->showLabelField = true;
    $this->service->fieldInfo = [
        'node' => 'link',
        'fields' => [
            'value' => ['node' => 'linkValue'],
            'label' => ['node' => 'linkLabel'],
        ],
    ];
    $this->service->feedData = ['linkLabel' => 'Visit us'];

    expect($this->service->parseField())->toBeNull();
});

test('sub-field mapping normalizes url without scheme', function() {
    $this->service->fieldInfo = [
        'node' => 'link',
        'fields' => [
            'value' => ['node' => 'linkValue'],
        ],
    ];
    $this->service->feedData = ['linkValue' => 'www.example.com'];

    expect($this->service->parseField())->toBe([
        'value' => 'https://www.example.com',
        'type' => 'url',
    ]);
});

test('all sub fields resolving empty returns null', function() {
    $this->service->fieldInfo = [
        'node' => 'link',
        'fields' => [
            'value' => ['node' => 'linkValue'],
        ],
    ];
    $this->service->feedData = ['somethingElse' => 'https://example.com'];

    expect($this->service->parseField())->toBeNull();
});

test('type defaults to url when not mapped', function() {
    // https://github.com/craftcms/feed-me/issues/1510 - Link values used to import
    // incorrectly because no link type was ever set on the prepped data.
    $this->service->fieldInfo = [
        'node' => 'link',
        'fields' => [
            'value' => ['node' => 'linkValue'],
        ],
    ];
    $this->service->feedData = ['linkValue' => 'https://example.com'];

    $result = $this->service->parseField();

    expect($result['type'])->toBe('url');
    expect($result['value'])->toBe('https://example.com');
});

test('explicitly mapped type is not overridden', function() {
    $this->service->fieldInfo = [
        'node' => 'link',
        'fields' => [
            'type' => ['node' => 'linkType'],
            'value' => ['node' => 'linkValue'],
        ],
    ];
    $this->service->feedData = [
        'linkType' => 'email',
        'linkValue' => 'person@example.com',
    ];

    $result = $this->service->parseField();

    expect($result['type'])->toBe('email');
    expect($result['value'])->toBe('mailto:person@example.com');
});

test('label and advanced fields pass through when mapped', function() {
    // https://github.com/craftcms/feed-me/issues/1754 - the Link field mapping used to
    // only expose a single generic value input; label/advanced sub-fields like `target`
    // now map through into the returned data.
    $this->service->field->showLabelField = true;
    $this->service->field->advancedFields = ['target'];
    $this->service->fieldInfo = [
        'node' => 'link',
        'fields' => [
            'value' => ['node' => 'linkValue'],
            'label' => ['node' => 'linkLabel'],
            'target' => ['node' => 'linkTarget'],
        ],
    ];
    $this->service->feedData = [
        'linkValue' => 'https://example.com',
        'linkLabel' => 'Visit us',
        'linkTarget' => '_blank',
    ];

    $result = $this->service->parseField();

    expect($result['value'])->toBe('https://example.com');
    expect($result['label'])->toBe('Visit us');
    expect($result['target'])->toBe('_blank');
});
