<?php

namespace craft\feedme\tests\Feature\Services;

use craft\elements\Entry as EntryElement;
use craft\feedme\models\FeedModel;
use craft\feedme\Plugin;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

// getRawData() resolves each host before fetching it, so these tests need DNS for
// example.com and example.org. The mock handler answers every request without sending it.
beforeEach(function() {
    $this->settings = Plugin::$plugin->getSettings();
    $this->originalSettings = [
        'clientOptions' => $this->settings->clientOptions,
        'requestOptions' => $this->settings->requestOptions,
        'feedOptions' => $this->settings->feedOptions,
    ];

    $this->requests = [];
    $this->mock = new MockHandler(array_fill(0, 5, new Response(200, [], '{}')));
    $handler = HandlerStack::create($this->mock);
    $handler->push(Middleware::history($this->requests));

    $this->settings->clientOptions = [
        'handler' => $handler,
        'auth' => ['clientuser', 'clientpass'],
        'headers' => ['X-Client' => 'kept'],
    ];
    $this->settings->requestOptions = [
        'auth' => ['requestuser', 'requestpass'],
        'headers' => ['X-Api-Key' => 'request-secret'],
    ];

    $this->feed = new FeedModel([
        'name' => 'Credentialed feed',
        'feedUrl' => 'https://example.com/feed.json',
        'feedType' => 'json',
        'elementType' => EntryElement::class,
        'duplicateHandle' => ['add'],
        'passkey' => 'test-passkey',
        'backup' => false,
        'setEmptyValues' => false,
    ]);
    Plugin::$plugin->feeds->saveFeed($this->feed);

    $this->sentRequest = function(): \Psr\Http\Message\RequestInterface {
        expect($this->requests)->toHaveCount(1);
        return $this->requests[0]['request'];
    };
});

afterEach(function() {
    foreach ($this->originalSettings as $name => $value) {
        $this->settings->$name = $value;
    }
});

it('sends the feed credentials to the feed URL origin', function() {
    // a next page on the same origin, as pagination fetches it
    $response = Plugin::$plugin->data->getRawData('https://example.com/feed.json?page=2', $this->feed->id);

    expect($response['success'])->toBeTrue();
    $request = ($this->sentRequest)();
    expect($request->getHeaderLine('Authorization'))->toBe('Basic ' . base64_encode('requestuser:requestpass'));
    expect($request->getHeaderLine('X-Api-Key'))->toBe('request-secret');
});

it('sends no feed credentials to another origin', function() {
    // e.g. a pagination URL taken from the feed's content
    $response = Plugin::$plugin->data->getRawData('https://example.org/steal', $this->feed->id);

    expect($response['success'])->toBeTrue();
    $request = ($this->sentRequest)();
    expect($request->hasHeader('Authorization'))->toBeFalse();
    expect($request->hasHeader('X-Api-Key'))->toBeFalse();
    // headers from clientOptions that aren't credentials are still sent
    expect($request->getHeaderLine('X-Client'))->toBe('kept');
});

it('treats a different scheme or port as another origin', function(string $url) {
    Plugin::$plugin->data->getRawData($url, $this->feed->id);

    expect(($this->sentRequest)()->hasHeader('Authorization'))->toBeFalse();
})->with([
    'http' => 'http://example.com/feed.json?page=2',
    'port' => 'https://example.com:8443/feed.json?page=2',
]);

it('sends no Authorization header from clientOptions to another origin', function() {
    $this->settings->clientOptions['headers'] = ['Authorization' => 'Bearer client-token'];
    $this->settings->requestOptions = [];

    Plugin::$plugin->data->getRawData('https://example.org/steal', $this->feed->id);

    expect(($this->sentRequest)()->hasHeader('Authorization'))->toBeFalse();
});

it('compares with the saved feed URL, not the feed URL of the current page', function() {
    // a later page's URL isn't saved, so the first cross-origin hop can't make its origin trusted
    $this->feed->feedUrl = 'https://example.org/page2.json';

    Plugin::$plugin->data->getRawData('https://example.org/page3.json', $this->feed->id);

    expect(($this->sentRequest)()->hasHeader('Authorization'))->toBeFalse();
});

it('uses per-feed request options on the feed URL origin', function() {
    $this->settings->feedOptions = [
        $this->feed->id => ['requestOptions' => ['headers' => ['X-Api-Key' => 'feed-secret']]],
    ];

    Plugin::$plugin->data->getRawData('https://example.com/feed.json?page=2', $this->feed->id);

    expect(($this->sentRequest)()->getHeaderLine('X-Api-Key'))->toBe('feed-secret');
});

it('sends no feed credentials when the feed URL redirects to another origin', function() {
    $this->settings->requestOptions['cert'] = '/path/to/client.pem';
    $this->settings->requestOptions['curl'] = [CURLOPT_SSLKEY => '/path/to/client.key'];
    $this->settings->requestOptions['query'] = ['api_key' => 'query-secret'];
    $this->settings->requestOptions['allow_redirects'] = ['referer' => true];
    $this->settings->requestOptions['body'] = 'token=body-secret';
    $this->mock->reset();
    $this->mock->append(
        // a 307 keeps the request body
        new Response(307, ['Location' => 'https://example.org/elsewhere']),
        new Response(200, [], '{}'),
    );

    $response = Plugin::$plugin->data->getRawData('https://example.com/feed.json', $this->feed->id);

    expect($response['success'])->toBeTrue();
    // the history middleware sees each request before credentials are dropped, so check what the handler got
    $request = $this->mock->getLastRequest();
    expect((string)$request->getUri())->toBe('https://example.org/elsewhere');
    expect($request->hasHeader('Authorization'))->toBeFalse();
    expect($request->hasHeader('X-Api-Key'))->toBeFalse();
    expect($request->getHeaderLine('X-Client'))->toBe('kept');
    expect($request->hasHeader('Referer'))->toBeFalse();
    expect((string)$request->getBody())->toBe('');
    $options = $this->mock->getLastOptions();
    expect($options)->not->toHaveKey('cert');
    expect($options['curl'])->not->toHaveKey(CURLOPT_SSLKEY);
    // the URL validator still pins the redirect target
    expect($options['curl'])->toHaveKey(CURLOPT_RESOLVE);
});

it('keeps the feed credentials when the feed URL redirects to its own origin', function() {
    $this->mock->reset();
    $this->mock->append(
        new Response(302, ['Location' => 'https://example.com/feed-v2.json']),
        new Response(200, [], '{}'),
    );

    Plugin::$plugin->data->getRawData('https://example.com/feed.json', $this->feed->id);

    $request = $this->mock->getLastRequest();
    expect((string)$request->getUri())->toBe('https://example.com/feed-v2.json');
    expect($request->getHeaderLine('X-Api-Key'))->toBe('request-secret');
});
