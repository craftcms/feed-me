<?php

namespace craft\feedme\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $name
 * @property string $feedUrl
 * @property string|null $feedType
 * @property string|null $primaryElement
 * @property string $elementType
 * @property string|null $elementGroup
 * @property int|string|null $siteId
 * @property int|null $sortOrder
 * @property bool|int $singleton
 * @property-read string|null $duplicateHandle
 * @property-write array|string|null $duplicateHandle
 * @property bool|int $updateSearchIndexes
 * @property string|null $paginationNode
 * @property string|null $fieldMapping
 * @property string|null $fieldUnique
 * @property string $passkey
 * @property bool|int $backup
 * @property bool|int $setEmptyValues
 */
class FeedRecord extends ActiveRecord
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritDoc
     */
    public static function tableName(): string
    {
        return '{{%feedme_feeds}}';
    }
}
