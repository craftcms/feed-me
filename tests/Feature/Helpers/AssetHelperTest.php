<?php

namespace craft\feedme\tests\Feature\Helpers;

use craft\elements\Asset as AssetElement;
use craft\feedme\helpers\AssetHelper;
use craft\feedme\tests\Helpers\ElementFactory;

it('uses the existing asset when the mapping has no conflict strategy', function() {
    // Mappings built outside the control panel can leave out `options.conflict`, which should
    // behave like the control panel's default, "Use existing asset", and not replace the file
    // or upload a renamed copy.
    $volume = ElementFactory::createVolume();
    $existing = ElementFactory::createAsset($volume);

    $ids = AssetHelper::fetchRemoteImage(
        ['https://example.com/' . $existing->getFilename()],
        ['options' => ['upload' => true]],
        ['updateSearchIndexes' => true],
        folderId: $existing->folderId,
    );

    expect($ids)->toBe([$existing->id]);
    expect(AssetElement::find()->volumeId($volume->id)->count())->toEqual(1);
});
