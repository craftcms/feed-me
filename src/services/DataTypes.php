<?php

namespace craft\feedme\services;

use ArrayAccess;
use Cake\Utility\Hash;
use Craft;
use craft\base\Component;
use craft\errors\MissingComponentException;
use craft\feedme\base\DataTypeInterface;
use craft\feedme\datatypes\Atom;
use craft\feedme\datatypes\Csv;
use craft\feedme\datatypes\GoogleSheet;
use craft\feedme\datatypes\Json;
use craft\feedme\datatypes\MissingDataType;
use craft\feedme\datatypes\Rss;
use craft\feedme\datatypes\Xml;
use craft\feedme\events\FeedDataEvent;
use craft\feedme\events\RegisterFeedMeDataTypesEvent;
use craft\feedme\helpers\BaseHelper;
use craft\feedme\models\FeedModel;
use craft\feedme\Plugin;
use craft\helpers\Component as ComponentHelper;
use CraftCms\UrlValidator\GuzzleMiddleware;
use CraftCms\UrlValidator\UrlValidationException;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use yii\base\Event;
use yii\base\InvalidConfigException;

/**
 *
 * @property-read mixed $registeredDataTypes
 */
class DataTypes extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_REGISTER_FEED_ME_DATA_TYPES = 'registerFeedMeDataTypes';
    public const EVENT_BEFORE_FETCH_FEED = 'onBeforeFetchFeed';
    public const EVENT_AFTER_FETCH_FEED = 'onAfterFetchFeed';
    public const EVENT_AFTER_PARSE_FEED = 'onAfterParseFeed';


    // Properties
    // =========================================================================

    /**
     * @var array
     */
    private array $_dataTypes = [];

    /**
     * @var mixed
     */
    private mixed $_headers = null;

    // Public Methods
    // =========================================================================

    /**
     * @inheritDoc
     */
    public function init(): void
    {
        parent::init();

        foreach ($this->getRegisteredDataTypes() as $dataTypeClass) {
            $dataType = $this->createDataType($dataTypeClass);

            // Does this data type exist in Craft right now?
            if (!class_exists($dataType->getClass())) {
                continue;
            }

            // strtolower for backwards compatibility
            $handle = strtolower($dataType::displayName());

            $this->_dataTypes[$handle] = $dataType;
        }
    }

    /**
     * @return array
     */
    public function dataTypesList(): array
    {
        $list = [];

        foreach ($this->_dataTypes as $handle => $dataType) {
            $list[$handle] = $dataType::$name;
        }

        return $list;
    }

    /**
     * @param $handle
     * @return mixed|null
     */
    public function getRegisteredDataType($handle): mixed
    {
        return $this->_dataTypes[$handle] ?? null;
    }

    /**
     * @return array
     */
    public function getRegisteredDataTypes(): array
    {
        $event = new RegisterFeedMeDataTypesEvent([
            'dataTypes' => [
                Atom::class,
                Csv::class,
                GoogleSheet::class,
                Json::class,
                Rss::class,
                Xml::class,
            ],
        ]);

        $this->trigger(self::EVENT_REGISTER_FEED_ME_DATA_TYPES, $event);

        return $event->dataTypes;
    }

    /**
     * @param $config
     * @return DataTypeInterface
     * @throws InvalidConfigException
     */
    public function createDataType($config): DataTypeInterface
    {
        if (is_string($config)) {
            $config = ['type' => $config];
        }

        try {
            $dataType = ComponentHelper::createComponent($config, DataTypeInterface::class);
        } catch (MissingComponentException $e) {
            $config['errorMessage'] = $e->getMessage();
            $config['expectedType'] = $config['type'];
            unset($config['type']);

            $dataType = new MissingDataType($config);
        }

        /** @var DataTypeInterface $dataType */
        return $dataType;
    }

    /**
     * @param $url
     * @param null $feedId
     * @return array
     * @throws GuzzleException
     */
    public function getRawData($url, $feedId = null): array
    {
        $event = new FeedDataEvent([
            'url' => $url,
            'feedId' => $feedId,
        ]);

        Event::trigger(static::class, self::EVENT_BEFORE_FETCH_FEED, $event);

        if ($event->response) {
            return $event->response;
        }

        $url = $event->url;
        $url = Craft::getAlias($url);

        // Does this look like a local filesystem path?
        if (BaseHelper::isLocalPath($url) && @file_exists($url)) {
            error_clear_last();

            $filepath = realpath($url);

            if (!$filepath) {
                $response = ['success' => false, 'error' => Craft::t('feed-me', 'File path cannot be found.')];

                return $this->_triggerEventAfterFetchFeed([
                    'url' => $url,
                    'feedId' => $feedId,
                    'response' => $response,
                ]);
            }

            if (!$this->isFilepathAllowed($filepath)) {
                $response = ['success' => false, 'error' => Craft::t('feed-me', 'Access to this file path is not permitted.')];

                return $this->_triggerEventAfterFetchFeed([
                    'url' => $url,
                    'feedId' => $feedId,
                    'response' => $response,
                ]);
            }

            $data = @file_get_contents($filepath);

            $error = error_get_last();

            if ($error) {
                $response = ['success' => false, 'error' => $error['message']];
            } elseif (!$data) {
                $response = ['success' => false, 'error' => Craft::t('feed-me', 'Unable to parse data.')];
            } else {
                $response = ['success' => true, 'data' => $data];
            }

            return $this->_triggerEventAfterFetchFeed([
                'url' => $url,
                'feedId' => $feedId,
                'response' => $response,
            ]);
        }

        // validate
        try {
            $curlOptResolve = BaseHelper::urlValidator()->curlResolve($url);
        } catch (UrlValidationException $e) {
            // the error will be logged from the datatype that called this method, so let's not duplicate that here
            return $this->_triggerEventAfterFetchFeed([
                'url' => $url,
                'feedId' => $feedId,
                'response' => ['success' => false, 'error' => $e->getMessage()],
            ]);
        }

        try {
            $client = Plugin::$plugin->service->createGuzzleClient($feedId);
            $options = Plugin::$plugin->service->getRequestOptions($feedId);

            // a feed can point to a URL on another origin, such as its next page, so only send
            // the feed's credentials and request options to the origin of its saved feed URL
            if ($feedId) {
                $feedUrl = Plugin::$plugin->feeds->getFeedById($feedId)?->feedUrl;
                $feedUri = $feedUrl ? new Uri(Craft::getAlias($feedUrl)) : null;

                if (!$feedUri || UriComparator::isCrossOrigin($feedUri, new Uri($url))) {
                    $client = $this->withoutCredentials($client);
                    $options = [];
                } else {
                    $client = $this->withSameOriginCredentials($client, $feedUri, array_keys($options['headers'] ?? []));
                }
            }

            // Pin the hostname/port to the IPs we just validated.
            $options['curl'][CURLOPT_RESOLVE] = $curlOptResolve;

            // validate and pin every redirect target too
            if (!GuzzleMiddleware::attach($client, BaseHelper::urlValidator())) {
                // the client uses a custom handler, so only the pinned URL can be validated; don't follow redirects
                $options[RequestOptions::ALLOW_REDIRECTS] = false;
            }

            $resp = $client->request('GET', $url, $options);
            $data = (string)$resp->getBody();

            // Save headers for later
            $this->_headers = $resp->getHeaders();

            $response = ['success' => true, 'data' => $data];
        } catch (Exception $e) {
            $response = ['success' => false, 'error' => $e->getMessage()];
            Craft::$app->getErrorHandler()->logException($e);
        }

        return $this->_triggerEventAfterFetchFeed([
            'url' => $url,
            'feedId' => $feedId,
            'response' => $response,
        ]);
    }

    /**
     * @param $feedModel
     * @param bool $usePrimaryElement
     * @return mixed
     */
    public function getFeedData($feedModel, bool $usePrimaryElement = true): mixed
    {
        $feedDataResponse = $feedModel->getDataType()->getFeed($feedModel->feedUrl, $feedModel, $usePrimaryElement);

        $event = new FeedDataEvent([
            'url' => $feedModel->feedUrl,
            'response' => $feedDataResponse,
            'feedId' => $feedModel->id,
        ]);

        Event::trigger(static::class, self::EVENT_AFTER_PARSE_FEED, $event);

        return $event->response;
    }

    /**
     * @param $data
     * @return array
     */
    public function getFeedNodes($data): array
    {
        if (!is_array($data)) {
            return [];
        }

        $tree = [];
        $this->_parseNodeTree($tree, $data);
        $nodes = [];

        $elements = (count($data) > 1) ? ' elements' : ' element';
        $nodes[''] = '/root (x' . count($data) . $elements . ')';

        foreach ($tree as $key => $value) {
            $elements = ($value > 1) ? ' elements' : ' element';
            $index = array_values(array_slice(explode('/', $key), -1))[0];

            if (!isset($nodes[$index])) {
                $nodes[$index] = $key . ' (x' . $value . $elements . ')';
            }
        }

        return $nodes;
    }

    /**
     * @param $data
     * @return array
     */
    public function getFeedMapping($data): array
    {
        if (!is_array($data)) {
            return [];
        }

        $mappingPaths = [];

        // Go through entire feed and grab all nodes - that way, it's normalised across the entire feed
        // as some nodes don't exist on the first primary element, but do throughout the feed.
        foreach (Hash::flatten($data, '/') as $nodePath => $value) {
            $feedPath = preg_replace('/(\/\d+\/)/', '/', $nodePath);
            $feedPath = preg_replace('/^(\d+\/)|(\/\d+)/', '', $feedPath);

            // The above is used to normalise repeatable nodes. Paths to nodes will look similar to:
            // 0.Assets.Asset.0.Img.0 - we want to change this to Assets/Asset/Img, This is mostly
            // for user-friendliness, we don't need to keep specific details on what is repeatable
            // or not. That's for the feed-parsing stage (and is greatly improved from our first iteration!)

            if (!isset($mappingPaths[$feedPath])) {
                $mappingPaths[$feedPath] = $value;
            }
        }

        return $mappingPaths;
    }

    /**
     * @param $element
     * @param $parsed
     * @return array|bool
     */
    public function findPrimaryElement($element, $parsed): array|bool
    {
        if (empty($parsed)) {
            return false;
        }

        // If no primary element, return root
        if (!$element) {
            return $parsed;
        }

        // Ensure we return an array - even if only one element found
        if (isset($parsed[$element]) && is_array($parsed[$element])) {
            if (array_key_exists('0', $parsed[$element])) { // is multidimensional
                return $parsed[$element];
            }

            return [$parsed[$element]];
        }

        foreach ($parsed as $val) {
            if (is_array($val)) {
                $return = $this->findPrimaryElement($element, $val);

                if ($return !== false) {
                    return $return;
                }
            }
        }

        return false;
    }

    /**
     * @param array $options
     * @return array|ArrayAccess|mixed|null
     */
    public function getFeedForTemplate(array $options = []): mixed
    {
        $pluginSettings = Plugin::$plugin->getSettings();

        $url = Hash::get($options, 'url');
        $type = Hash::get($options, 'type');
        $element = Hash::get($options, 'element');
        $cache = Hash::get($options, 'cache', true);

        $limit = Hash::get($options, 'limit');
        $offset = Hash::get($options, 'offset');

        // We can additionally fetch just the headers for the request if required
        $headers = Hash::get($options, 'headers');

        $cacheId = ($headers) ? $url . '#' . $element : $url . '#headers-' . $element;

        // Check for some required options
        if (!$url || !$type) {
            return [];
        }

        $feed = new FeedModel();
        $feed->feedUrl = $url;
        $feed->feedType = $type;

        if ($element) {
            $feed->primaryElement = $element;
        }

        // If cache explicitly set to false, always return latest data
        if ($cache === false) {
            if ($headers) {
                $data = $this->_headers;
            } else {
                $data = Hash::get($this->getFeedData($feed), 'data');
            }

            if ($offset) {
                $data = array_slice($data, $offset);
            }

            if ($limit) {
                $data = array_slice($data, 0, $limit);
            }

            return $data;
        }

        // We want some caching action!
        if (is_numeric($cache) || $cache === true) {
            $cache = (is_numeric($cache)) ? $cache : $pluginSettings->cache;

            $cachedRequest = $this->_getCache($cacheId);

            if ($cachedRequest) {
                return $cachedRequest;
            }

            if ($headers) {
                $data = $this->_headers;
            } else {
                $data = Hash::get($this->getFeedData($feed), 'data');
            }

            if ($offset) {
                $data = array_slice($data, $offset);
            }

            if ($limit) {
                $data = array_slice($data, 0, $limit);
            }

            $this->_setCache($cacheId, $data, $cache);
            return $data;
        }

        return [];
    }


    // Private
    // =========================================================================

    /**
     * @param $tree
     * @param $array
     * @param string $index
     */
    private function _parseNodeTree(&$tree, $array, string $index = ''): void
    {
        foreach ($array as $key => $val) {
            if (!is_numeric($key)) {
                if (is_array($val)) {
                    $count = count($val);

                    if (Hash::dimensions($val) == 1) {
                        $count = 1;
                    }

                    $tree[$index . '/' . $key] = $count;

                    $this->_parseNodeTree($tree, $val, $index . '/' . $key);
                }
            } elseif (is_array($val)) {
                $this->_parseNodeTree($tree, $val, $index);
            }
        }
    }

    /**
     * @param $url
     * @param $value
     * @param $duration
     * @return void
     */
    private function _setCache($url, $value, $duration): void
    {
        Craft::$app->cache->set(base64_encode(urlencode($url)), $value, $duration, null);
    }

    /**
     * @param $url
     * @return mixed
     */
    private function _getCache($url): mixed
    {
        return Craft::$app->cache->get(base64_encode(urlencode($url)));
    }

    /**
     * Trigger EVENT_AFTER_FETCH_FEED
     *
     * @param $data
     * @return mixed
     */
    private function _triggerEventAfterFetchFeed($data)
    {
        $event = new FeedDataEvent($data);

        Event::trigger(static::class, self::EVENT_AFTER_FETCH_FEED, $event);

        return $event->response;
    }

    /**
     * Returns a copy of a client without the credentials from its config,
     * the same ones remote asset downloads leave out for other origins.
     */
    private function withoutCredentials(Client $client): Client
    {
        $config = $client->getConfig();
        unset($config['auth'], $config['cookies'], $config['cert'], $config['ssl_key']);

        foreach (array_keys($config['headers'] ?? []) as $name) {
            if (in_array(strtolower($name), ['authorization', 'cookie'], true)) {
                unset($config['headers'][$name]);
            }
        }

        return Craft::createObject(Client::class, [$config]);
    }

    /**
     * Returns a copy of a client that drops the feed's credentials from redirects to another origin than the feed URL.
     *
     * Guzzle only drops the `Authorization` and `Cookie` headers and curl's HTTP auth on cross-origin redirects,
     * so this also drops the client certificate, raw curl options, the `Referer` header, the request body, and the headers set in the feed's request options.
     * The URL validator's middleware runs after this one, so it still pins each hop with `CURLOPT_RESOLVE`.
     *
     * @param string[] $headerNames
     */
    private function withSameOriginCredentials(Client $client, Uri $feedUri, array $headerNames): Client
    {
        $config = $client->getConfig();

        if (!$config['handler'] instanceof HandlerStack) {
            // redirects aren't followed without a handler stack
            return $client;
        }

        // the stack might be used elsewhere, so add the middleware to a copy
        $config['handler'] = clone $config['handler'];
        $config['handler']->push(fn(callable $handler) => function(RequestInterface $request, array $options) use ($handler, $feedUri, $headerNames) {
            if (UriComparator::isCrossOrigin($feedUri, $request->getUri())) {
                // `Referer` can hold the feed URL's query, and a 307/308 redirect keeps the request body
                foreach ([...$headerNames, 'Authorization', 'Cookie', 'Referer', 'Content-Type', 'Content-Length'] as $name) {
                    $request = $request->withoutHeader($name);
                }
                $request = $request->withBody(Utils::streamFor(''));
                unset($options['cert'], $options['ssl_key'], $options['curl']);
            }

            return $handler($request, $options);
        }, 'feed-me:same-origin-credentials');

        return Craft::createObject(Client::class, [$config]);
    }

    private function isFilepathAllowed(string $filepath): bool
    {
        // disallow if the filename starts with a dot
        $basename = basename($filepath);
        if (str_starts_with($basename, '.')) {
            return false;
        }

        // disallow if the $filepath is within one of the restricted directories
        if (Craft::$app->getSecurity()->isRestrictedDir($filepath)) {
            return false;
        }

        return true;
    }
}
