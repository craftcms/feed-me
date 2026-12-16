<?php

namespace craft\feedme\tests\Feature\Base;

use Craft;
use craft\feedme\Plugin;
use craft\web\Request;

it('encodes debug output on the feeds/debug action', function() {
    // Plugin::debug() only prints when the request path ends in `debug`.
    $request = $this->createMock(Request::class);
    $request->method('getIsConsoleRequest')->willReturn(false);
    $request->method('getSegment')->willReturn('debug');

    $originalRequest = Craft::$app->getRequest();
    Craft::$app->set('request', $request);

    try {
        ob_start();
        Plugin::debug(['summary' => '<img src=x onerror=alert(1)> & more']);
        $output = ob_get_clean();
    } finally {
        Craft::$app->set('request', $originalRequest);
    }

    expect($output)
        ->toStartWith('<pre>')
        ->not->toContain('<img')
        ->toContain('[summary] =&gt; &lt;img src=x onerror=alert(1)&gt; &amp; more');
});
