<?php

namespace craft\feedme\helpers;

use Cake\Utility\Hash;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset as AssetElement;
use craft\errors\ElementNotFoundException;
use craft\feedme\Plugin;
use craft\fields\Assets;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\FileHelper;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\AssetIndexData;
use craft\models\FsListing;
use craft\models\VolumeFolder;
use CraftCms\UrlValidator\GuzzleMiddleware;
use CraftCms\UrlValidator\UrlValidationException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\RequestOptions;
use Throwable;
use yii\base\Exception;
use yii\base\InvalidArgumentException;

class AssetHelper
{
    /**
     * @var int The maximum number of redirects followed when downloading a file.
     */
    private const MAX_REDIRECTS = 10;

    // Public Methods
    // =========================================================================

    /**
     * @param $srcName
     * @param $dstName
     * @param int $chunkSize
     * @param bool $returnbytes
     * @param int|null $feedId
     * @return bool|int
     */
    public static function downloadFile($srcName, $dstName, int $chunkSize = 1, bool $returnbytes = true, int $feedId = null): bool|int
    {
        $curlOptResolve = null;
        $srcName = Craft::getAlias($srcName);

        if (BaseHelper::isLocalPath($srcName) && @file_exists($srcName)) {
            error_clear_last();

            $srcName = realpath($srcName);

            if (!$srcName) {
                return false;
            }

            // disallow if the filename starts with a dot
            $basename = basename($srcName);
            if (str_starts_with($basename, '.')) {
                return false;
            }

            // disallow if the $srcName is within one of the restricted directories
            if (Craft::$app->getSecurity()->isRestrictedDir($srcName)) {
                return false;
            }
        } else {
            // validate
            try {
                $curlOptResolve = BaseHelper::urlValidator()->curlResolve($srcName);
            } catch (UrlValidationException $e) {
                return false;
            }
        }

        $assetDownloadGuzzle = Plugin::$plugin->service->getConfig('assetDownloadGuzzle', $feedId);
        // local files can't be fetched with Guzzle
        if ($assetDownloadGuzzle && $curlOptResolve !== null) {
            $fp = fopen($dstName, 'wb');
            $response = null;
            $client = self::createDownloadClient($feedId, $srcName);
            try {
                $options = [
                    RequestOptions::SINK => $fp,
                    // Pin the hostname/port to the IPs we just validated.
                    'curl' => [CURLOPT_RESOLVE => $curlOptResolve],
                    // save the response body as-is, so a small compressed response can't expand into a huge file
                    RequestOptions::HEADERS => ['Accept-Encoding' => 'identity'],
                    RequestOptions::DECODE_CONTENT => false,
                ];

                $response = $client->get($srcName, $options);
            } catch (Throwable $e) {
            }

            // Guzzle closes the sink when the request fails without a response
            if (is_resource($fp)) {
                fclose($fp);
            }

            if ($response?->getStatusCode() !== 200) {
                return false;
            }

            // disallow empty downloads
            clearstatcache(true, $dstName);

            return (bool)filesize($dstName);
        }

        $assetDownloadCurl = Plugin::$plugin->service->getConfig('assetDownloadCurl', $feedId);

        // Provide some legacy support
        if ($assetDownloadCurl) {
            $fp = fopen($dstName, 'wb');
            $url = $srcName;
            $redirects = 0;

            while (true) {
                $ch = curl_init($url);

                // only keep the body of the final response
                ftruncate($fp, 0);
                rewind($fp);

                curl_setopt($ch, CURLOPT_FILE, $fp);
                // redirects are followed manually, so that each redirect target can be validated
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                if ($curlOptResolve !== null) {
                    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
                    // Pin the hostname/port to the IPs we just validated.
                    curl_setopt($ch, CURLOPT_RESOLVE, $curlOptResolve);
                }

                curl_exec($ch);
                $statusCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $redirectUrl = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                unset($ch);

                if ($curlOptResolve === null || $statusCode < 300 || $statusCode >= 400 || !$redirectUrl) {
                    break;
                }

                try {
                    if (self::MAX_REDIRECTS <= $redirects++) {
                        throw new UrlValidationException("Too many redirects for $srcName.");
                    }

                    $curlOptResolve = BaseHelper::urlValidator()->curlResolve($redirectUrl);
                } catch (UrlValidationException $e) {
                    fclose($fp);

                    return false;
                }

                $url = $redirectUrl;
            }

            return fclose($fp);
        }

        $fp = fopen($dstName, 'wb');

        $newChunkSize = $chunkSize * (1024 * 1024);
        $bytesCount = 0;
        $url = $srcName;
        $context = null;
        if ($curlOptResolve !== null) {
            Craft::$app->getDeprecator()->log('feed-me.assetDownloadFopen', 'Downloading remote assets with `fopen()` is deprecated, and isn’t protected against DNS rebinding. Remove the `assetDownloadGuzzle` and `assetDownloadCurl` settings from `config/feed-me.php` to download assets with Guzzle instead.');

            // redirects are followed manually, so that each redirect target can be validated
            $context = stream_context_create(['http' => ['follow_location' => 0]]);
        }

        $handle = fopen($url, 'rb', false, $context);

        if ($handle === false) {
            return false;
        }

        $redirects = 0;
        while ($context !== null && ($location = self::getRedirectLocation($handle)) !== null) {
            fclose($handle);

            try {
                if (self::MAX_REDIRECTS <= $redirects++) {
                    throw new UrlValidationException("Too many redirects for $srcName.");
                }

                $url = BaseHelper::resolveRedirectUrl($url, $location);
                BaseHelper::urlValidator()->validate($url);
            } catch (Throwable $e) {
                fclose($fp);

                return false;
            }

            $handle = fopen($url, 'rb', false, $context);

            if ($handle === false) {
                return false;
            }
        }

        while (!feof($handle)) {
            $data = fread($handle, $newChunkSize);
            fwrite($fp, $data, strlen($data));

            if ($returnbytes) {
                $bytesCount += strlen($data);
            }
        }

        $status = fclose($handle);

        fclose($fp);

        if ($returnbytes && $status) {
            return $bytesCount;
        }

        return $status;
    }

    /**
     * Check if the file exists in the FS - if it does, index it (like via asset indexing) and return it
     * otherwise return false and proceed with creating the asset
     *
     * @param $urlFromFeed
     * @param $fieldInfo
     * @param $feed
     * @param $field
     * @param $element
     * @param $folderId
     * @param $newFilename
     * @return AssetElement|bool
     * @throws \craft\errors\AssetDisallowedExtensionException
     * @throws \craft\errors\FsException
     * @throws \craft\errors\MissingAssetException
     * @throws \craft\errors\VolumeException
     * @throws \yii\base\InvalidConfigException
     */
    public static function indexExistingFile($urlFromFeed, string $conflict, $field = null, $element = null, $folderId = null, $newFilename = null): ElementInterface|bool
    {
        // if the conflict strategy is to replace or create, just bail straight away
        // and allow for creation of the asset even the file exists
        if ($conflict == AssetElement::SCENARIO_REPLACE || $conflict == AssetElement::SCENARIO_CREATE) {
            return false;
        }
        $folder = self::_getAssetFolder($folderId, $field, $element);
        $volume = $folder->getVolume();
        $filename = $newFilename ? AssetsHelper::prepareAssetName($newFilename, false) : self::getRemoteUrlFilename($urlFromFeed);

        // get the url/path of the asset we're supposed to end up with
        $asset = new AssetElement();
        $asset->setFilename($filename);
        $asset->folderId = $folder->id;
        $asset->folderPath = $folder->path;
        $asset->volumeId = $volume->id;
        $targetUrl = AssetsHelper::generateUrl($asset);

        $rootUrl = $volume->getRootUrl() ?? '';
        $targetPath = str_replace($rootUrl, '', $targetUrl);

        // check if it exists
        if (!$volume->fileExists($targetPath)) {
            // if it doesn't - proceed with createAsset()
            return false;
        }

        // if it does - index it
        $listing = new FsListing([
            'dirname' => pathinfo($targetPath, PATHINFO_DIRNAME),
            'basename' => pathinfo($targetPath, PATHINFO_BASENAME),
            'type' => 'file',
            'dateModified' => $volume->getDateModified($targetPath),
            'fileSize' => $volume->getFileSize($targetPath),
        ]);

        $indexEntry = new AssetIndexData([
            'volumeId' => $volume->id,
            'uri' => $listing->getUri(),
            'size' => $listing->getFileSize(),
            'timestamp' => $listing->getDateModified(),
            'isDir' => $listing->getIsDir(),
        ]);

        return Craft::$app->getAssetIndexer()->indexFileByEntry($indexEntry);
    }

    /**
     * @param array $urls
     * @param $fieldInfo
     * @param $feed
     * @param null $field
     * @param null $element
     * @param null $folderId
     * @param null $newFilename
     * @return array
     * @throws Exception
     */
    public static function fetchRemoteImage(array $urls, $fieldInfo, $feed, $field = null, $element = null, $folderId = null, $newFilename = null): array
    {
        $uploadedAssets = [];

        $conflict = Hash::get($fieldInfo, 'options.conflict', AssetElement::SCENARIO_INDEX);

        $tempFeedMePath = self::createTempFeedMePath();

        // Download each image. Note we've already checked if there's an existing asset and if the
        // user has set to use that instead, so we're good to proceed.
        foreach ($urls as $url) {
            try {
                $indexedAsset = self::indexExistingFile($url, $conflict, $field, $element, $folderId, $newFilename);

                if ($indexedAsset instanceof ElementInterface) {
                    $uploadedAssets[] = $indexedAsset->id;
                } else {
                    $filename = $newFilename ? AssetsHelper::prepareAssetName($newFilename, false) : self::getRemoteUrlFilename($url);

                    $fetchedImage = $tempFeedMePath . $filename;

                    // But also check if we've downloaded this recently, use the copy in the temp directory
                    $cachedImage = FileHelper::findFiles($tempFeedMePath, [
                        'only' => [$filename],
                        'recursive' => false,
                    ]);

                    Plugin::info('Fetching remote image `{i}` - `{j}`', ['i' => $url, 'j' => $filename]);

                    $downloadFileResult = true;
                    if (!$cachedImage) {
                        $downloadFileResult = self::downloadFile($url, $fetchedImage, 1, true, $feed['id']);
                    } else {
                        $fetchedImage = $cachedImage[0];
                    }

                    if ($downloadFileResult === false) {
                        // don't leave a partial download behind, or it'll be picked up as a cached image next time
                        if (file_exists($fetchedImage)) {
                            @unlink($fetchedImage);
                        }

                        Plugin::error('Failed to create asset from `{i}`', ['i' => $url]);
                    } else {
                        $result = self::createAsset($fetchedImage, $filename, $folderId, $field, $element, $conflict, Hash::get($feed, 'updateSearchIndexes'));

                        if ($result) {
                            $uploadedAssets[] = $result;
                        } else {
                            Plugin::error('Failed to create asset from `{i}`', ['i' => $url]);
                        }
                    }
                }
            } catch (Throwable $e) {
                if ($field) {
                    Plugin::error('`{handle}` - Asset error: `{url}` - `{e}`.', ['url' => $url, 'e' => $e->getMessage(), 'handle' => $field->handle]);
                } else {
                    Plugin::error('Asset error: `{url}` - `{e}`.', ['url' => $url, 'e' => $e->getMessage()]);
                }
                Craft::$app->getErrorHandler()->logException($e);
            }
        }

        return $uploadedAssets;
    }

    /**
     * @param $base64
     * @param $fieldInfo
     * @param $feed
     * @param null $field
     * @param null $element
     * @param null $folderId
     * @return array
     * @throws Exception
     */
    public static function createBase64Image($base64, $fieldInfo, $feed, $field = null, $element = null, $folderId = null): array
    {
        $uploadedAssets = [];
        $fetchedImageWithExtension = '';

        $conflict = Hash::get($fieldInfo, 'options.conflict', AssetElement::SCENARIO_INDEX);

        $tempFeedMePath = self::createTempFeedMePath();

        // Download each image. Note we've already checked if there's an existing asset and if the
        // user has set to use that instead, so we're good to proceed.
        foreach ($base64 as $dataString) {
            try {
                // Remove leading "data:mime/type;base64," string.
                [, $encodedString] = explode(',', $dataString);

                $filename = md5($encodedString);
                $fetchedImage = $tempFeedMePath . $filename;

                // Decode string and write to file.
                $decodedImage = base64_decode($encodedString);
                FileHelper::writeToFile($fetchedImage, $decodedImage);

                // Get mime type and create file with proper file extension.
                $mimeType = FileHelper::getMimeType($fetchedImage, null, false);
                $extensions = FileHelper::getExtensionsByMimeType($mimeType);
                $filename .= '.' . $extensions[0];
                $fetchedImageWithExtension = $tempFeedMePath . $filename;
                FileHelper::writeToFile($fetchedImageWithExtension, $decodedImage);

                $result = self::createAsset($fetchedImageWithExtension, $filename, $folderId, $field, $element, $conflict, Hash::get($feed, 'updateSearchIndexes'));

                if ($result) {
                    $uploadedAssets[] = $result;
                } else {
                    Plugin::error('Failed to create asset from `{i}`', ['i' => $dataString]);
                }
            } catch (Throwable $e) {
                Plugin::error('Base64 error: `{url}` - `{e}`.', ['url' => $fetchedImageWithExtension, 'e' => $e->getMessage()]);
                Craft::$app->getErrorHandler()->logException($e);
                echo Html::encode($e->getMessage());
            }
        }

        return $uploadedAssets;
    }

    /**
     * @param string $tempFilePath
     * @param string $filename
     * @param int|null $folderId
     * @param Assets|null $field
     * @param ElementInterface|null $element
     * @param string $conflict
     * @param bool $updateSearchIndexes
     * @return bool|int
     * @throws ElementNotFoundException
     * @throws Exception
     * @throws Throwable
     * @throws \craft\errors\VolumeException
     * @throws \yii\base\InvalidConfigException
     */
    private static function createAsset(string $tempFilePath, string $filename, ?int $folderId, $field, ?ElementInterface $element, string $conflict, bool $updateSearchIndexes): bool|int
    {
        $assets = Craft::$app->getAssets();
        $folder = self::_getAssetFolder($folderId, $field, $element);

        // Create the new asset (even if we're setting it to replace)
        $asset = new AssetElement();
        $asset->tempFilePath = $tempFilePath;
        $asset->setFilename($filename);
        $asset->newFolderId = $folder->id;
        $asset->volumeId = $folder->volumeId;
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(AssetElement::SCENARIO_CREATE);

        Plugin::info('Creating asset with content `{i}`', [
            'i' => Json::encode([
                'tempFilePath' => $tempFilePath,
                'filename' => $filename,
                'newFolderId' => $folder->id,
                'volumeId' => $folder->volumeId,
                'avoidFilenameConflicts' => true,
                'scenario' => AssetElement::SCENARIO_CREATE,
                'conflict' => $conflict,
            ]),
        ]);

        $result = Craft::$app->getElements()->saveElement($asset, true, true, $updateSearchIndexes);

        if ($result) {
            // Annoyingly, you have to create the asset field, then move it to the temp directly, then replace the conflicting
            // asset, so there's a bit more work here than I would've thought...
            if ($asset->conflictingFilename !== null && $conflict === AssetElement::SCENARIO_REPLACE) {
                $conflictingAsset = AssetElement::findOne(['folderId' => $folder->id, 'filename' => $asset->conflictingFilename]);

                if ($conflictingAsset) {
                    Plugin::info('Replacing existing asset `#{i}` with `#{j}`', ['i' => $conflictingAsset->id, 'j' => $asset->id]);

                    $tempPath = $asset->getCopyOfFile();
                    $assets->replaceAssetFile($conflictingAsset, $tempPath, $conflictingAsset->filename);
                    Craft::$app->getElements()->deleteElement($asset);

                    return $conflictingAsset->id;
                }
            }

            return $asset->id;
        }

        return false;
    }

    /**
     * @return string
     * @throws Exception
     */
    private static function createTempFeedMePath(): string
    {
        $tempFeedMePath = Craft::$app->getPath()->getTempPath() . '/feedme/';

        if (!is_dir($tempFeedMePath)) {
            FileHelper::createDirectory($tempFeedMePath);
        }

        return $tempFeedMePath;
    }

    /**
     * @param $url
     * @return string
     */
    public static function getRemoteUrlFilename($url): string
    {
        // Function to extract a filename from a URL path. It does not query the actual URL, however.
        // There are some tricky cases being tested again, and mostly revolves around query strings. We do our best to figure it out!
        // http://example.com/test.php
        // http://example.com/test.php?pubid=image.jpg
        // http://example.com/image.jpg?width=1280&cid=5049
        // http://example.com/image.jpg?width=1280&cid=5049&un=support%40gdomain.com
        // http://example.com/test
        // http://example.com/test?width=1280&cid=5049
        // http://example.com/test?width=1280&cid=5049&un=support%40gdomain.com

        $extension = self::getRemoteUrlExtension($url);

        // PathInfo can't really deal with query strings, so remove it
        $filename = UrlHelper::stripQueryString($url);

        // Can we easily get the extension for this URL?
        $filename = pathinfo($filename, PATHINFO_FILENAME);

        // If there was a query string, append it so this asset remains unique
        $query = parse_url($url, PHP_URL_QUERY);

        if ($query) {
            $filename .= '-' . $query;
        }

        return AssetsHelper::prepareAssetName("$filename.$extension");
    }

    /**
     * @param $url
     * @return string
     */
    public static function getRemoteUrlExtension($url): string
    {
        // PathInfo can't really deal with query strings, so remove it
        $extension = UrlHelper::stripQueryString($url);

        // Can we easily get the extension for this URL?
        $extension = StringHelper::toLowerCase(pathinfo($extension, PATHINFO_EXTENSION));

        // We might now have a perfectly acceptable extension, but is it real and allowed by Craft?
        if (!in_array($extension, Craft::$app->getConfig()->getGeneral()->allowedFileExtensions, true)) {
            $extension = '';
        }

        // If we can't easily determine the extension of the url, fetch it
        if (!$extension) {
            // validate
            try {
                $curlOptResolve = BaseHelper::urlValidator()->curlResolve($url);
            } catch (UrlValidationException $e) {
                return '';
            }

            $client = Plugin::$plugin->service->createGuzzleClient();
            $response = null;
            // Pin the hostname/port to the IPs we just validated.
            $options = ['curl' => [CURLOPT_RESOLVE => $curlOptResolve]];

            // validate and pin every redirect target too
            if (!GuzzleMiddleware::attach($client, BaseHelper::urlValidator())) {
                // the client uses a custom handler, so only the pinned URL can be validated; don't follow redirects
                $options[RequestOptions::ALLOW_REDIRECTS] = false;
            }

            // Try using HEAD requests (for performance), if it fails use GET
            try {
                $response = $client->head($url, $options);
            } catch (Throwable $e) {
            }

            try {
                if (!$response) {
                    $response = $client->get($url, $options);
                }
            } catch (Throwable $e) {
            }

            if ($response) {
                $contentType = $response->getHeader('Content-Type');

                if (isset($contentType[0])) {
                    // Because some servers cram unnecessary things into the Content-Type header.
                    $contentType = explode(';', $contentType[0]);
                    // Convert MIME type to extension
                    $extension = FileHelper::getExtensionByMimeType($contentType[0]);
                }
            }
        }

        return StringHelper::toLowerCase($extension);
    }

    /**
     * Creates a Guzzle client for downloading assets, which always sends requests via curl,
     * so that the hostname of every request (including redirects) stays pinned to the validated IPs.
     *
     * Credentials from the client config are only sent when the asset is on the same origin as the feed.
     */
    private static function createDownloadClient(?int $feedId, string $url): Client
    {
        $config = Plugin::$plugin->service->createGuzzleClient($feedId)->getConfig();

        // feeds can list assets on any host, so don't send credentials meant for the feed to them
        $feedUrl = $feedId ? Plugin::$plugin->feeds->getFeedById($feedId)?->feedUrl : null;
        $feedUrl = $feedUrl ? Craft::getAlias($feedUrl) : null;
        if (!$feedUrl || UriComparator::isCrossOrigin(new Uri($feedUrl), new Uri($url))) {
            unset($config['auth'], $config['cookies'], $config['cert'], $config['ssl_key']);

            foreach (array_keys($config['headers'] ?? []) as $name) {
                if (in_array(strtolower($name), ['authorization', 'cookie'], true)) {
                    unset($config['headers'][$name]);
                }
            }
        }

        $handler = $config['handler'] ?? null;

        if ($handler instanceof HandlerStack) {
            // keep any configured middleware, but swap the handler for curl;
            // clone the stack first, as it might be used elsewhere
            $handler = clone $handler;
            $handler->setHandler(new CurlHandler());
        } else {
            $handler = HandlerStack::create(new CurlHandler());
        }

        // validate and pin every redirect target too
        GuzzleMiddleware::push($handler, BaseHelper::urlValidator());
        $config['handler'] = $handler;

        return Craft::createObject(Client::class, [$config]);
    }

    /**
     * Returns the Location header of an HTTP stream's response if it's a redirect.
     *
     * @param resource $handle
     * @return string|null
     */
    private static function getRedirectLocation($handle): ?string
    {
        $headers = stream_get_meta_data($handle)['wrapper_data'] ?? null;

        if (!is_array($headers) || !preg_match('/^HTTP\/\S+\s+3\d\d\b/i', $headers[0] ?? '')) {
            return null;
        }

        foreach ($headers as $header) {
            if (stripos($header, 'Location:') === 0) {
                return trim(substr($header, 9));
            }
        }

        return null;
    }

    /**
     * Find and return folder for an asset by folder id or field and element
     *
     * @param int|null $folderId
     * @param Assets|null $field
     * @param ElementInterface|null $element
     * @return VolumeFolder
     */
    private static function _getAssetFolder(?int $folderId, $field, ?ElementInterface $element): VolumeFolder
    {
        if (!$folderId) {
            if (!$field) {
                throw new InvalidArgumentException('$folderId and $field cannot both be null.');
            }
            $folderId = $field->resolveDynamicPathToFolderId($element);
        }

        $folder = Craft::$app->getAssets()->findFolder(['id' => $folderId]);

        if (!$folder) {
            throw new InvalidArgumentException('Cannot find folder by ID.');
        }

        return $folder;
    }

    /**
     * Returns the file kinds that a selection condition group or rule limits assets to.
     *
     * Craft 6 stores an Assets field’s or Asset link type’s allowed kinds as File Type rules in its selection condition.
     *
     * Kinds are intersected across an AND group’s rules and combined across an OR group’s, where any rule that
     * doesn’t limit kinds leaves the whole OR group unlimited.
     *
     * @param object $component
     * @return string[]|null The kinds, or `null` if it doesn’t limit them
     */
    public static function getConditionKinds(object $component): ?array
    {
        if (is_a($component, 'CraftCms\Cms\Asset\Conditions\FileTypeConditionRule')) {
            return $component->getValues() ?: null;
        }

        if (!is_a($component, 'CraftCms\Cms\Condition\Contracts\ConditionGroupInterface')) {
            return null;
        }

        $kinds = array_map(fn($rule) => self::getConditionKinds($rule), $component->getRules());

        if (($component->operator->value ?? 'and') === 'or') {
            return !$kinds || in_array(null, $kinds, true) ? null : array_values(array_unique(array_merge(...$kinds)));
        }

        $kinds = array_filter($kinds, fn($kind) => $kind !== null);

        return $kinds ? array_values(array_intersect(...$kinds)) : null;
    }
}
