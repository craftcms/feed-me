<?php

namespace craft\feedme\events;

use yii\base\Event;

class ElementEvent extends Event
{
    // Properties
    // =========================================================================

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
}
