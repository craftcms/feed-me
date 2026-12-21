<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\feedme\tests\Helpers;

use Closure;
use craft\feedme\Plugin;

/**
 * Sets the plugin's per-feed `feedOptions` for the length of a callback.
 */
class FeedOptions
{
    public static function override(array $feedOptions, Closure $callback): mixed
    {
        $settings = Plugin::$plugin->getSettings();
        $original = $settings->feedOptions;
        $settings->feedOptions = $feedOptions;

        try {
            return $callback();
        } finally {
            $settings->feedOptions = $original;
        }
    }
}
