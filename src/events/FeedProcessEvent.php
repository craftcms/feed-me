<?php

namespace craft\feedme\events;

use craft\events\CancelableEvent;

class FeedProcessEvent extends CancelableEvent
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
    public mixed $contentData = null;

    /**
     * @var mixed
     */
    public mixed $element = null;
}
