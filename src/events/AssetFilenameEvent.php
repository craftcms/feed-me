<?php

namespace craft\feedme\events;

use yii\base\Event;

class AssetFilenameEvent extends Event
{
    // Properties
    // =========================================================================

    /**
     * @var mixed
     */
    public $field;

    /**
     * @var mixed
     */
    public $element;

    /**
     * @var mixed
     */
    public $fieldValue;

    /**
     * @var mixed
     */
    public $filenames;
}
