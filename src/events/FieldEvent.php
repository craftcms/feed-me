<?php

namespace craft\feedme\events;

use yii\base\Event;

class FieldEvent extends Event
{
    // Properties
    // =========================================================================

    /**
     * @var mixed
     */
    public mixed $feed = null;

    /**
     * @var mixed
     */
    public mixed $feedData = null;

    /**
     * @var mixed
     */
    public mixed $fieldHandle = null;

    /**
     * @var mixed
     */
    public mixed $fieldInfo = null;

    /**
     * @var mixed
     */
    public mixed $parsedValue = null;

    /**
     * @var mixed
     */
    public mixed $element = null;
}
