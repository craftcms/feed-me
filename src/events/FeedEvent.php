<?php

namespace craft\feedme\events;

use yii\base\Event;

class FeedEvent extends Event
{
    // Properties
    // =========================================================================

    /**
     * @var mixed
     */
    public mixed $feed = null;

    /**
     * @var bool
     */
    public bool $isNew = false;
}
