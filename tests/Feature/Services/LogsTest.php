<?php

namespace craft\feedme\tests\Feature\Services;

use Craft;
use craft\web\View;

/**
 * Renders the Logs page's own template, inside a bare layout so no control panel chrome is needed.
 */
function renderLogsPage(array $logEntries): string
{
    $view = Craft::$app->getView();
    $parentLayout = $view->getTwig()->createTemplate('{% block content %}{% endblock %}');

    return $view->renderTemplate('feed-me/logs/index', [
        'logEntries' => $logEntries,
        'show' => '',
        'parentLayout' => $parentLayout,
    ], View::TEMPLATE_MODE_CP);
}

function logEntry(string $message, array $extra = []): array
{
    return array_merge([
        'type' => 'info',
        'date' => new \DateTime(),
        'message' => $message,
        'key' => 'step1',
    ], $extra);
}

it('encodes HTML in log messages, including text that closes a code span', function() {
    // A feed value with a backtick ends the code span the message puts it in.
    $html = renderLogsPage([
        logEntry('Invalid JSON: ...<a href autofocus onfocus=alert(1)>', [
            'type' => 'error',
            'items' => [
                logEntry('Data ready to import `{"title":"x` <a id=injected onfocus=alert(2)>y</a> `"}`.'),
            ],
        ]),
    ]);

    expect($html)
        ->not->toContain('<a href autofocus')
        ->not->toContain('<a id=injected')
        ->not->toContain('onfocus=alert(1)>')
        ->toContain('&lt;a href autofocus onfocus=alert(1)&gt;')
        ->toContain('&lt;a id=injected onfocus=alert(2)&gt;');
});

it('encodes a feed host’s HTTP error body quoted in an “Unable to reach” row', function() {
    // The HTTP client's error message quotes the start of the response body, outside any code span.
    $html = renderLogsPage([
        logEntry("Unable to reach https://feeds.example/f.json. Message: Server error: `GET https://feeds.example/f.json` resulted in a `500 Internal Server Error` response:\n<a href=# autofocus id=fromhost onfocus=import('//feeds.example/x.js')>x</a>\n", [
            'type' => 'error',
        ]),
    ]);

    expect($html)
        ->not->toContain('<a href=# autofocus id=fromhost')
        ->toContain('&lt;a href=# autofocus id=fromhost onfocus=import(&#039;//feeds.example/x.js&#039;)&gt;')
        ->toContain('<code>GET https://feeds.example/f.json</code>');
});

it('still renders code spans and element links in log messages', function() {
    $html = renderLogsPage([
        logEntry('Entry [`#12`](https://example.test/admin/entries/news/12) added successfully.'),
        logEntry('Match existing element with data `{"title":"Tom & Jerry"}`.'),
    ]);

    expect($html)
        ->toContain('<a href="https://example.test/admin/entries/news/12"><code>#12</code></a>')
        ->toContain('<code>{&quot;title&quot;:&quot;Tom &amp; Jerry&quot;}</code>');
});

it('encodes & in element link URLs only once, in top-level and detail rows', function() {
    // Element edit URLs can carry several query params, e.g. with query-string routing on a multi-site install.
    $html = renderLogsPage([
        logEntry('Entry [`#12`](https://example.test/index.php?p=admin/entries/news/12&site=fr&draftId=3) added successfully.', [
            'items' => [
                logEntry('Existing element [`#13`](https://example.test/index.php?p=admin/entries/news/13&site=de&draftId=4) found.'),
            ],
        ]),
        // Literal `&amp;` text outside a link must still show as typed.
        logEntry('Imported AT&amp;T, see [docs](https://example.test/?a=1&b=2).'),
    ]);

    expect($html)
        ->toContain('<a href="https://example.test/index.php?p=admin/entries/news/12&amp;site=fr&amp;draftId=3"><code>#12</code></a>')
        ->toContain('<a href="https://example.test/index.php?p=admin/entries/news/13&amp;site=de&amp;draftId=4"><code>#13</code></a>')
        ->toContain('Imported AT&amp;amp;T, see <a href="https://example.test/?a=1&amp;b=2">docs</a>')
        ->not->toContain('&amp;amp;site')
        ->not->toContain('&amp;amp;draftId');
});

it('drops script URLs from reference-style links in top-level and detail rows', function() {
    // A feed host's error body can start new lines, so it can define a Markdown link reference.
    $html = renderLogsPage([
        logEntry("Unable to reach https://feeds.example/f.json. Message: Server error:\n[open][r]\n\n[r]: javascript:alert(1)\n", [
            'type' => 'error',
            'items' => [
                logEntry("Base64 error:\n[detail][s]\n\n[s]: JavaScript:alert(2)\n"),
            ],
        ]),
    ]);

    expect(strtolower($html))->not->toContain('javascript:alert');
    expect($html)
        ->toContain('>open</a>')
        ->toContain('>detail</a>');
});
