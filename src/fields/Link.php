<?php

namespace craft\feedme\fields;

use Cake\Utility\Hash;
use Craft;
use craft\base\Element as BaseElement;
use craft\db\Table;
use craft\elements\Asset as AssetElement;
use craft\elements\Category as CategoryElement;
use craft\elements\Entry as EntryElement;
use craft\errors\InvalidSubpathException;
use craft\feedme\base\Field;
use craft\feedme\base\FieldInterface;
use craft\feedme\events\FeedProcessEvent;
use craft\feedme\helpers\AssetHelper;
use craft\feedme\helpers\DataHelper;
use craft\feedme\helpers\FieldHelper;
use craft\feedme\Plugin;
use craft\feedme\services\Process;
use craft\fields\Link as LinkField;
use craft\fields\linktypes\Asset as AssetLinkType;
use craft\fields\linktypes\BaseElementLinkType;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Section;
use craft\services\ElementSources;
use Throwable;
use WeakMap;
use yii\base\Event;

/**
 *
 * @property-read string $mappingTemplate
 */
class Link extends Field implements FieldInterface
{
    // Properties
    // =========================================================================

    /**
     * @var string
     */
    public static string $name = 'Link';

    /**
     * @var string
     */
    public static string $class = LinkField::class;

    /**
     * @var WeakMap|null Assets uploaded to the temporary upload folder, to move once the element being imported is saved
     * @see _uploadLinkedAsset()
     */
    private static ?WeakMap $_assetsToMove = null;

    // Templates
    // =========================================================================

    /**
     * @inheritDoc
     */
    public function getMappingTemplate(): string
    {
        return 'feed-me/_includes/fields/link';
    }

    // Static Methods
    // =========================================================================

    /**
     * Returns the field's element link types (e.g. Asset, Entry), with the options for matching their elements,
     * and for assets, the volumes new assets can be uploaded to.
     *
     * @param LinkField $field
     * @return array
     */
    public static function getElementLinkTypes($field): array
    {
        $linkTypes = [];

        foreach ($field->getLinkTypes() as $typeId => $linkType) {
            if (!$linkType instanceof BaseElementLinkType) {
                continue;
            }

            $elementType = self::_elementType($linkType);

            $matchOptions = [
                ['value' => 'id', 'label' => Craft::t('app', 'ID')],
                ['value' => 'title', 'label' => Craft::t('app', 'Title')],
            ];

            if ($linkType instanceof AssetLinkType) {
                $matchOptions[] = ['value' => 'filename', 'label' => Craft::t('app', 'Filename')];
            } elseif ($elementType::hasUris()) {
                $matchOptions[] = ['value' => 'slug', 'label' => Craft::t('app', 'Slug')];
            }

            foreach (self::_getMatchFields($linkType) as $matchField) {
                $matchOptions[] = ['value' => $matchField->handle, 'label' => $matchField->name];
            }

            $volumeOptions = [];

            if ($linkType instanceof AssetLinkType) {
                foreach (self::_getVolumeIds($linkType) ?? Craft::$app->getVolumes()->getAllVolumeIds() as $volumeId) {
                    $volume = Craft::$app->getVolumes()->getVolumeById($volumeId);

                    if ($volume) {
                        $volumeOptions[] = ['value' => $volume->uid, 'label' => $volume->name];
                    }
                }
            }

            $linkTypes[$typeId] = [
                'name' => $linkType::displayName(),
                'matchOptions' => $matchOptions,
                'volumeOptions' => $volumeOptions,
            ];
        }

        return $linkTypes;
    }

    // Public Methods
    // =========================================================================

    /**
     * @inheritDoc
     */
    public function parseField(): mixed
    {
        $preppedData = [];

        $fields = Hash::get($this->fieldInfo, 'fields');

        if (!$fields) {
            return $this->parseLegacyMapping();
        }

        foreach ($fields as $subFieldHandle => $subFieldInfo) {
            $preppedData[$subFieldHandle] = DataHelper::fetchValue($this->feedData, $subFieldInfo, $this->feed);
        }

        if (empty(
            array_filter($preppedData, function($val) {
                return $val !== null;
            })
        )) {
            return null;
        }

        if (empty($preppedData['type'] ?? '')) {
            $preppedData['type'] = 'url';
        }

        // Protect against sending an empty array
        if (!$preppedData) {
            return null;
        }

        $link = $this->_parseLinkedElement($preppedData);

        if ($link !== null && !array_key_exists('value', $link)) {
            return $link;
        }

        return $this->serializeLink($link);
    }

    // Private Methods
    // =========================================================================

    /**
     * Parses a flat mapping saved before Link fields had a dedicated parser.
     */
    private function parseLegacyMapping(): mixed
    {
        $value = $this->fetchValue();

        // see DefaultField::parseField() - allow empty strings when setting empty values
        if ($value === '' && $this->feed['setEmptyValues']) {
            return '';
        }

        if ($value === null || $value === '' || !is_scalar($value)) {
            return null;
        }

        $value = (string)$value;

        // Process renders Twig shorthand after every field is parsed, but only in strings
        if (str_contains($value, '{') && Plugin::$plugin->service->getConfig('parseTwig', $this->feed['id'])) {
            return $value;
        }

        // Craft detects the link type from a string, but only normalizes the value (such as
        // adding `https://`) when it's given the type
        $link = $this->field->normalizeValue($value, $this->element);

        return $this->serializeLink($link ? ['type' => $link->getType(), 'value' => $value] : null);
    }

    /**
     * Returns the link the way Craft serializes it, so DataHelper::compareElementContent() can
     * match it against the element's existing value.
     */
    private function serializeLink(?array $link): mixed
    {
        $link = $this->field->normalizeValue($link, $this->element);

        // Process skips null values, so an empty link has to be an empty string to clear
        // the field when setting empty values. DefaultField::parseField() does the same.
        if ($link === null) {
            return $this->feed['setEmptyValues'] ? '' : null;
        }

        return $this->field->serializeValue($link, $this->element);
    }

    /**
     * Links to an element (e.g. an asset or entry), if the link's type is mapped to one. The element is matched by
     * the mapped attribute or field, and for assets, can be uploaded if there isn't one. Otherwise, the link falls
     * back to its value as a URL.
     *
     * @param array $preppedData
     * @return array|null
     */
    private function _parseLinkedElement(array $preppedData): ?array
    {
        $typeId = $preppedData['type'];
        $elementInfo = Hash::get($this->fieldInfo, 'elements.' . $typeId);
        $linkType = $this->field?->getLinkTypes()[$typeId] ?? null;

        if (!$elementInfo || !$linkType instanceof BaseElementLinkType) {
            return $preppedData;
        }

        $identifier = DataHelper::fetchValue($this->feedData, $elementInfo, $this->feed);

        // Without an identifier, use the mapped value as is, like when no element is mapped. That way an empty
        // value still clears the link when empty values are set.
        if ($identifier === null || $identifier === '' || !is_scalar($identifier)) {
            return $preppedData;
        }

        $elementType = self::_elementType($linkType);
        $elementName = $elementType::lowerDisplayName();
        $siteId = (int)(Hash::get($this->feed, 'siteId') ?: Craft::$app->getSites()->getCurrentSite()->id);

        $elementId = $this->_findLinkedElementId($linkType, $identifier, $elementInfo, $siteId);

        if (!$elementId && $linkType instanceof AssetLinkType && Hash::get($elementInfo, 'options.upload')) {
            $elementId = $this->_uploadLinkedAsset($linkType, $identifier, $elementInfo, $siteId);
        }

        if ($elementId) {
            // Link to the element on the site it was found on. Given a bare ID, Craft would use the current site,
            // which is the primary site during an import.
            $preppedData['value'] = sprintf('{%s:%s@%s:url}', $elementType::refHandle(), $elementId, $siteId);

            return $preppedData;
        }

        $value = $preppedData['value'] ?? null;

        if (is_string($value) && UrlHelper::isAbsoluteUrl($value) && isset($this->field->getLinkTypes()['url'])) {
            Plugin::info('`{handle}` - No {type} found for `{identifier}`, linking to `{url}` instead.', [
                'handle' => $this->fieldHandle,
                'type' => $elementName,
                'identifier' => Json::encode($identifier),
                'url' => $value,
            ]);

            $preppedData['type'] = 'url';

            return $preppedData;
        }

        Plugin::info('`{handle}` - No {type} found for `{identifier}`.', [
            'handle' => $this->fieldHandle,
            'type' => $elementName,
            'identifier' => Json::encode($identifier),
        ]);

        return null;
    }

    /**
     * @param BaseElementLinkType $linkType
     * @param mixed $identifier
     * @param array $elementInfo
     * @param int $siteId
     * @return int|null
     */
    private function _findLinkedElementId(BaseElementLinkType $linkType, mixed $identifier, array $elementInfo, int $siteId): ?int
    {
        $elementType = self::_elementType($linkType);
        $match = Hash::get($elementInfo, 'options.match') ?: 'id';

        $criteria = [
            'status' => null,
            $match => DataHelper::prepValueForElementMatch($identifier),
        ];

        if ($linkType instanceof AssetLinkType) {
            $allowedKinds = self::_getAllowedKinds($linkType);

            // An empty list means the link type doesn't allow any file kind
            if ($allowedKinds === []) {
                return null;
            }

            if ($allowedKinds !== null) {
                $criteria['kind'] = $allowedKinds;
            }
        }

        // Like Craft's link types, only link to elements with a URL on the site, which they might not have even
        // though their section has URLs on another site
        if ($elementType::hasUris()) {
            $criteria['uri'] = 'not :empty:';
        }

        if (Craft::$app->getIsMultiSite()) {
            $criteria['siteId'] = $siteId;
        }

        $message = match ($elementType::refHandle()) {
            'asset' => 'Search for existing asset with query `{i}`',
            'category' => 'Search for existing category with query `{i}`',
            'entry' => 'Search for existing entry with query `{i}`',
            'product' => 'Search for existing product with query `{i}`',
            'variant' => 'Search for existing variant with query `{i}`',
            default => 'Search for existing element with query `{i}`',
        };

        $sources = self::_getSources($linkType);

        // The link type allows elements in any of its sources, so look in its regular sources (e.g. sections), and
        // then in each custom source
        $queries = [];

        if ($sources === null) {
            $queries[] = [$criteria, null];
        } else {
            if ($sources['ids']) {
                $queries[] = [$criteria + [$sources['param'] => $sources['ids']], null];
            }

            // A custom source can include volumes without URLs, whose assets would link to nothing
            $conditionCriteria = $linkType instanceof AssetLinkType
                ? $criteria + ['volumeId' => self::_getUrlVolumeIds()]
                : $criteria;

            foreach ($sources['conditions'] as $condition) {
                $queries[] = [$conditionCriteria, $condition];
            }
        }

        foreach ($queries as [$queryCriteria, $condition]) {
            Plugin::info($message, ['i' => Json::encode($condition ? $queryCriteria + ['condition' => $condition] : $queryCriteria)]);

            $query = $elementType::find();
            Craft::configure($query, $queryCriteria);

            if ($condition) {
                // Apply the custom source's condition to a query of its own, as it can set the same params as the
                // query (e.g. `slug`), replacing what the element is matched by
                $sourceQuery = $elementType::find()->status(null)->siteId($queryCriteria['siteId'] ?? null);
                Craft::$app->getConditions()->createCondition($condition)->modifyQuery($sourceQuery);
                $query->andWhere(['elements.id' => $sourceQuery->select(['elements.id'])]);
            }

            $id = $query->ids()[0] ?? null;

            if ($id) {
                return (int)$id;
            }
        }

        return null;
    }

    /**
     * Uploads the asset a link points to, and sets the field it's matched by, so later imports find it.
     *
     * @param AssetLinkType $linkType
     * @param mixed $identifier
     * @param array $elementInfo
     * @param int $siteId The site to set the field on, which the asset is matched on
     * @return int|null
     */
    private function _uploadLinkedAsset(AssetLinkType $linkType, mixed $identifier, array $elementInfo, int $siteId): ?int
    {
        $url = DataHelper::fetchValue($this->feedData, Hash::get($elementInfo, 'url', []), $this->feed);

        if (!is_string($url) || !UrlHelper::isAbsoluteUrl($url)) {
            return null;
        }

        $allowedKinds = self::_getAllowedKinds($linkType);

        if ($allowedKinds !== null && !in_array(AssetsHelper::getFileKindByExtension(AssetHelper::getRemoteUrlFilename($url)), $allowedKinds, true)) {
            Plugin::info('`{handle}` - Not uploading `{url}`, as the link type doesn’t allow its file kind.', ['handle' => $this->fieldHandle, 'url' => $url]);

            return null;
        }

        $allowedVolumeIds = self::_getVolumeIds($linkType) ?? Craft::$app->getVolumes()->getAllVolumeIds();
        $volumeUid = Hash::get($elementInfo, 'options.volume');
        $volume = $volumeUid ? Craft::$app->getVolumes()->getVolumeByUid($volumeUid) : null;

        // The link type may no longer allow the volume chosen in the mapping
        if ($volume && !in_array($volume->id, $allowedVolumeIds)) {
            $volume = null;
        }

        // Default to the first volume the link type allows
        if (!$volume) {
            $volumeId = $allowedVolumeIds[0] ?? null;
            $volume = $volumeId ? Craft::$app->getVolumes()->getVolumeById($volumeId) : null;
        }

        // The folder path can be dynamic like an Assets field's upload location (e.g. `{slug}`), rendered against
        // the element being imported. The folder is created if it doesn't exist.
        $folderPath = trim((string)Hash::get($elementInfo, 'options.folderPath'), '/');
        $folder = null;
        $isTempFolder = false;

        if ($volume) {
            try {
                $folder = self::_ensureFolder($volume, $folderPath, $this->element);
            } catch (InvalidSubpathException $e) {
                // Like an Assets field's upload location: if the element is new, disabled, or a draft, the path
                // probably uses something it doesn't have yet, like `{slug}` or `{id}`, so upload to the temporary
                // upload folder, and move it once the element is saved
                if (
                    $this->element === null ||
                    !$this->element->id ||
                    !$this->element->enabled ||
                    ElementHelper::isDraft($this->element)
                ) {
                    $folder = Craft::$app->getAssets()->getUserTemporaryUploadFolder();
                    $isTempFolder = true;
                } else {
                    Plugin::error('`{handle}` - Invalid folder path `{path}`.', ['handle' => $this->fieldHandle, 'path' => $e->subpath]);
                }
            }
        }

        if (!$folder) {
            Plugin::error('`{handle}` - No folder to upload `{url}` to.', ['handle' => $this->fieldHandle, 'url' => $url]);

            return null;
        }

        $match = Hash::get($elementInfo, 'options.match') ?: 'id';
        $setsMatchField = (bool)$volume->getFieldLayout()->getFieldByHandle($match);

        // If the uploaded asset gets the field it's matched by, later imports find it by that, so always upload a new
        // file (renamed if the filename is taken) rather than reusing a file with the same name, which another
        // asset's identifier may be set on. Otherwise, reuse it, so the file isn't uploaded again on every import.
        // There's nothing to reuse in the temporary upload folder.
        $conflict = $setsMatchField || $isTempFolder ? AssetElement::SCENARIO_CREATE : AssetElement::SCENARIO_INDEX;
        $assetIds = AssetHelper::fetchRemoteImage([$url], ['options' => ['conflict' => $conflict]], $this->feed, null, $this->element, $folder->id);
        $assetId = $assetIds[0] ?? null;

        if (!$assetId) {
            return null;
        }

        $setMatchField = $setsMatchField ? ['match' => $match, 'identifier' => $identifier, 'siteId' => $siteId] : null;

        if ($isTempFolder) {
            // Assets in the temporary upload folder have no volume, so no field layout to set the match field in
            self::_moveWhenSaved($this->element, [
                'assetId' => (int)$assetId,
                'volumeId' => $volume->id,
                'folderPath' => $folderPath,
                'setMatchField' => $setMatchField,
                'handle' => $this->fieldHandle,
                'feed' => $this->feed,
            ]);
        } elseif ($setMatchField) {
            self::_setMatchField((int)$assetId, $setMatchField, $this->fieldHandle, $this->feed);
        }

        return (int)$assetId;
    }

    /**
     * Returns the folder at a path in a volume, rendered against an element, creating it if it doesn't exist.
     *
     * @param mixed $volume
     * @param string $folderPath
     * @param mixed $element
     * @return mixed
     * @throws InvalidSubpathException if the path can't be rendered
     */
    private static function _ensureFolder($volume, string $folderPath, $element)
    {
        [$folderPath, $folder] = AssetsHelper::resolveSubpath($volume, $folderPath, $element);

        return $folder ?? Craft::$app->getAssets()->ensureFolderByFullPathAndVolume($folderPath, $volume);
    }

    /**
     * Sets the field an uploaded asset is matched by, so later imports find it.
     *
     * @param int $assetId
     * @param array $setMatchField The field's handle (`match`), its value (`identifier`), and the site to set it on (`siteId`)
     * @param string $handle
     * @param mixed $feed
     */
    private static function _setMatchField(int $assetId, array $setMatchField, string $handle, $feed): void
    {
        ['match' => $match, 'identifier' => $identifier, 'siteId' => $siteId] = $setMatchField;
        $asset = AssetElement::find()->id($assetId)->siteId($siteId)->status(null)->one();

        if (!$asset) {
            return;
        }

        try {
            $asset->setFieldValue($match, $identifier);

            if (!Craft::$app->getElements()->saveElement($asset, true, true, Hash::get($feed, 'updateSearchIndexes'))) {
                Plugin::error('`{handle}` - Unable to set `{match}` on asset `#{id}`: `{e}`.', [
                    'handle' => $handle,
                    'match' => $match,
                    'id' => $assetId,
                    'e' => Json::encode($asset->getErrors()),
                ]);
            }
        } catch (Throwable $e) {
            Plugin::error('`{handle}` - Unable to set `{match}` on asset `#{id}`: `{e}`.', [
                'handle' => $handle,
                'match' => $match,
                'id' => $assetId,
                'e' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Moves an asset out of the temporary upload folder once the element being imported is saved, like an Assets field
     * does with its assets.
     *
     * @param mixed $element
     * @param array $move
     */
    private static function _moveWhenSaved($element, array $move): void
    {
        if (self::$_assetsToMove === null) {
            // Keyed by the element, so moves for an element that wasn't saved are dropped along with it
            self::$_assetsToMove = new WeakMap();

            Event::on(Process::class, Process::EVENT_STEP_AFTER_ELEMENT_SAVE, function(FeedProcessEvent $event) {
                if ($event->element) {
                    self::_moveTempAssets($event->element);
                }
            });
        }

        if (!isset(self::$_assetsToMove[$element])) {
            // Feed Me only reports saving the element it imports, but nested elements like a product's variants
            // are saved along with it, so also move the assets once the element itself is saved
            $element->on(BaseElement::EVENT_AFTER_SAVE, fn(Event $event) => self::_moveTempAssets($event->sender));
        }

        $moves = self::$_assetsToMove[$element] ?? [];
        $moves[] = $move;
        self::$_assetsToMove[$element] = $moves;
    }

    /**
     * Moves the assets uploaded to the temporary upload folder for an element, now that it's saved.
     *
     * @param mixed $element
     */
    private static function _moveTempAssets($element): void
    {
        $moves = self::$_assetsToMove[$element] ?? [];
        unset(self::$_assetsToMove[$element]);

        foreach ($moves as $move) {
            self::_moveTempAsset($element, $move);
        }
    }

    /**
     * Moves an asset from the temporary upload folder to its folder, now that the element it was uploaded for is saved.
     *
     * @param mixed $element
     * @param array $move
     */
    private static function _moveTempAsset($element, array $move): void
    {
        $asset = AssetElement::find()->id($move['assetId'])->status(null)->one();
        $volume = Craft::$app->getVolumes()->getVolumeById($move['volumeId']);

        if (!$asset || !$volume) {
            return;
        }

        try {
            $folder = self::_ensureFolder($volume, $move['folderPath'], $element);
            // Keep both files if the filename is taken, as an Assets field does
            $asset->avoidFilenameConflicts = true;
            $error = Craft::$app->getAssets()->moveAsset($asset, $folder) ? null : Json::encode($asset->getErrors());
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        if ($error !== null) {
            Plugin::error('`{handle}` - Unable to move asset `#{id}` to `{path}`: `{e}`.', [
                'handle' => $move['handle'],
                'id' => $asset->id,
                'path' => $move['folderPath'],
                'e' => $error,
            ]);

            return;
        }

        if ($move['setMatchField']) {
            self::_setMatchField($asset->id, $move['setMatchField'], $move['handle'], $move['feed']);
        }
    }

    /**
     * Returns the element type a link type links to.
     *
     * @param BaseElementLinkType $linkType
     * @return string
     */
    private static function _elementType(BaseElementLinkType $linkType): string
    {
        // elementType() is protected
        return (fn() => static::elementType())->call($linkType);
    }

    /**
     * Returns the file kinds an Asset link type allows.
     *
     * @param AssetLinkType $linkType
     * @return string[]|null The kinds, which can be empty if it allows none, or `null` if it allows any kind
     */
    private static function _getAllowedKinds(AssetLinkType $linkType): ?array
    {
        // Craft 5 has an `allowedKinds` setting, which it leaves unset when any kind is allowed
        if (property_exists($linkType, 'allowedKinds')) {
            return $linkType->allowedKinds ?: null;
        }

        // Craft 6 stores them as File Type rules in the link type's selection condition
        $condition = $linkType->getSelectionCondition();

        return $condition ? AssetHelper::getConditionKinds($condition->getConditionRules()) : null;
    }

    /**
     * Returns the IDs of the volumes an Asset link type allows, or `null` if it allows them all. Volumes the link
     * type only allows through a custom source aren't included, as there's no telling which volumes those are.
     *
     * @param AssetLinkType $linkType
     * @return int[]|null
     */
    private static function _getVolumeIds(AssetLinkType $linkType): ?array
    {
        return self::_getSources($linkType)['ids'] ?? null;
    }

    /**
     * Returns the sources a link type allows, or `null` if it allows them all:
     *
     * - `param`: the element query param for its regular sources (e.g. `sectionId` for `section:{uid}`)
     * - `ids`: the IDs of its regular sources, which can be empty
     * - `conditions`: the conditions of its custom sources
     *
     * @param BaseElementLinkType $linkType
     * @return array|null
     */
    private static function _getSources(BaseElementLinkType $linkType): ?array
    {
        $elementType = self::_elementType($linkType);
        [$sourceKind, $table, $param] = match (true) {
            // On Craft 6, an Asset link type's element type is a parent class of `craft\elements\Asset`
            $linkType instanceof AssetLinkType => ['volume', Table::VOLUMES, 'volumeId'],
            is_a($elementType, EntryElement::class, true) => ['section', Table::SECTIONS, 'sectionId'],
            is_a($elementType, CategoryElement::class, true) => ['group', Table::CATEGORYGROUPS, 'groupId'],
            is_a($elementType, 'craft\commerce\elements\Product', true) => ['productType', '{{%commerce_producttypes}}', 'typeId'],
            default => [null, null, null],
        };

        // A link type set to allow all sources only allows the ones Craft offers for it, e.g. not volumes or
        // sections without URLs
        $sources = $linkType->sources ?? self::_getAvailableSourceKeys($linkType);

        // Sources that no longer exist are left out, so if none are left, nothing is allowed
        $ids = [];
        $conditions = [];

        foreach ($sources as $source) {
            if ($source === '*') {
                continue;
            }

            if (str_starts_with($source, 'custom:')) {
                $condition = ElementHelper::findSource($elementType, $source, ElementSources::CONTEXT_FIELD)['condition'] ?? null;

                if ($condition) {
                    $conditions[] = $condition;
                }

                continue;
            }

            if ($source === 'singles' && $sourceKind === 'section') {
                foreach (Craft::$app->getEntries()->getSectionsByType(Section::TYPE_SINGLE) as $section) {
                    $ids[] = $section->id;
                }

                continue;
            }

            [$kind, $uid] = array_pad(explode(':', $source, 2), 2, null);

            if ($kind !== $sourceKind || !$uid) {
                // A source we can't narrow down by, so allow them all
                return null;
            }

            $id = Db::idByUid($table, $uid);

            // Like Craft's Asset link type, skip volumes without URLs, even if they're selected
            if ($id && $sourceKind === 'volume' && !self::_volumeHasUrls(Craft::$app->getVolumes()->getVolumeById($id))) {
                continue;
            }

            if ($id) {
                $ids[] = $id;
            }
        }

        // We can't narrow down other element types' regular sources
        if (!$param && !$conditions) {
            return null;
        }

        return ['param' => $param, 'ids' => $ids, 'conditions' => $conditions];
    }

    /**
     * Returns the sources Craft offers for a link type that allows all of them.
     *
     * @param BaseElementLinkType $linkType
     * @return string[]
     */
    private static function _getAvailableSourceKeys(BaseElementLinkType $linkType): array
    {
        // Craft's Asset link type also leaves out volumes the current user can't view, which is all of them in a
        // queue job, so only leave out the ones without URLs
        if ($linkType instanceof AssetLinkType) {
            return array_map(
                fn(int $id) => 'volume:' . Craft::$app->getVolumes()->getVolumeById($id)->uid,
                self::_getUrlVolumeIds(),
            );
        }

        // availableSourceKeys() is protected
        return (fn() => $this->availableSourceKeys())->call($linkType);
    }

    /**
     * Returns the IDs of the volumes whose assets have URLs.
     *
     * @return int[]
     */
    private static function _getUrlVolumeIds(): array
    {
        $ids = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            if (self::_volumeHasUrls($volume)) {
                $ids[] = $volume->id;
            }
        }

        return $ids;
    }

    /**
     * Returns whether a volume's assets have URLs.
     *
     * @param mixed $volume
     * @return bool
     */
    private static function _volumeHasUrls($volume): bool
    {
        // Craft 6 volumes have URLs themselves, rather than their filesystems
        return (bool)(method_exists($volume, 'sourceHasUrls') ? $volume->sourceHasUrls() : $volume->getFs()->hasUrls);
    }

    /**
     * Returns the custom fields that elements can be matched by: those in the field layouts of the sources the
     * link type allows, which can be used as a unique identifier.
     *
     * @param BaseElementLinkType $linkType
     * @return array
     */
    private static function _getMatchFields(BaseElementLinkType $linkType): array
    {
        $sources = self::_getSources($linkType);
        // There's no telling which layouts a custom source's elements have, so look in them all
        $ids = $sources && !$sources['conditions'] ? $sources['ids'] : null;
        $elementType = self::_elementType($linkType);
        $layouts = [];

        if ($linkType instanceof AssetLinkType) {
            foreach ($ids ?? Craft::$app->getVolumes()->getAllVolumeIds() as $volumeId) {
                $layouts[] = Craft::$app->getVolumes()->getVolumeById($volumeId)?->getFieldLayout();
            }
        } elseif (is_a($elementType, EntryElement::class, true)) {
            // Only entries in sections can be linked to, not nested entries
            $sections = $ids !== null
                ? array_map(fn(int $sectionId) => Craft::$app->getEntries()->getSectionById($sectionId), $ids)
                : Craft::$app->getEntries()->getAllSections();

            foreach (array_filter($sections) as $section) {
                foreach ($section->getEntryTypes() as $entryType) {
                    $layouts[] = $entryType->getFieldLayout();
                }
            }
        } elseif (is_a($elementType, CategoryElement::class, true)) {
            foreach ($ids ?? Craft::$app->getCategories()->getAllGroupIds() as $groupId) {
                $layouts[] = Craft::$app->getCategories()->getGroupById($groupId)?->getFieldLayout();
            }
        } else {
            $layouts = Craft::$app->getFields()->getLayoutsByType($elementType);
        }

        $fields = [];

        foreach (array_filter($layouts) as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                if (FieldHelper::fieldCanBeUniqueId($field)) {
                    $fields[$field->handle] = $field;
                }
            }
        }

        return array_values($fields);
    }
}
