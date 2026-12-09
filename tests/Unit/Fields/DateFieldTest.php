<?php

namespace craft\feedme\tests\Unit\Fields;

use craft\feedme\fields\Date;
use craft\feedme\tests\Helpers\FieldServiceFactory;
use craft\fields\Date as DateField;

beforeEach(function() {
    $this->service = FieldServiceFactory::create(Date::class, new DateField());
    $this->service->feedData = ['date' => '03/04/2018'];
});

test('a mapping without a date format uses auto', function() {
    // Mappings built outside the control panel can leave out `options.match`.
    // https://github.com/craftcms/feed-me/issues/1655
    $this->service->fieldInfo = ['node' => 'date'];

    expect($this->service->parseField()->format('Y-m-d'))->toBe('2018-03-04');
});

test('a mapping with a date format uses it', function() {
    $this->service->fieldInfo = ['node' => 'date', 'options' => ['match' => 'world']];

    expect($this->service->parseField()->format('Y-m-d'))->toBe('2018-04-03');
});
