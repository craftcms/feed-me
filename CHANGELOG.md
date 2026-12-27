# Release Notes for Feed Me

## Unreleased

- Fixed a bug where an exception thrown while parsing a single field discarded the entire feed item even when `continueOnError` was enabled, and updated `EVENT_BEFORE_PARSE_FIELD` / `EVENT_BEFORE_PARSE_NATIVE_FIELD` to apply modifications made by event handlers. ([#1753](https://github.com/craftcms/feed-me/issues/1753))

## 6.21.0 - 2026-12-21

- Improved the field mapping screen for Matrix fields. ([#1791](https://github.com/craftcms/feed-me/issues/1791), [#1808](https://github.com/craftcms/feed-me/pull/1808))
- Log messages on the Logs page are now HTML-encoded before they’re rendered as Markdown, so HTML in a message is shown as text.
- Added the `allowLoopbackForPrivateHosts` config setting. ([#1810](https://github.com/craftcms/feed-me/issues/1810), [#1812](https://github.com/craftcms/feed-me/pull/1812))
- Updated craftcms/url-validator to 1.3.0. ([#1812](https://github.com/craftcms/feed-me/pull/1812))
- Fixed a JavaScript error that prevented saving feed mappings when a relation field’s elements had a Link field. ([#1809](https://github.com/craftcms/feed-me/issues/1809), [#1811](https://github.com/craftcms/feed-me/pull/1811))
- Fixed a bug where feed URLs whose hostnames were only defined in the hosts file couldn’t be resolved. ([#1810](https://github.com/craftcms/feed-me/issues/1810), [#1812](https://github.com/craftcms/feed-me/pull/1812))
- Fixed a bug where per-feed `dataDelimiter` overrides in `feedOptions` were ignored. ([#676](https://github.com/craftcms/feed-me/issues/676), [#1816](https://github.com/craftcms/feed-me/pull/1816))
- Fixed a bug where the field mapping screen hid the header of a Link, Table, or similar field when it was the first field in a Matrix block’s tab. ([#1791](https://github.com/craftcms/feed-me/issues/1791), [#1808](https://github.com/craftcms/feed-me/pull/1808))
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) XSS vulnerability. (GHSA-wm4v-xg9h-2f63)

## 6.20.0 - 2026-12-13

- Added the ability to import Link field values that link to elements matched by an attribute or custom field, and to upload linked assets that don’t exist yet. ([#1803](https://github.com/craftcms/feed-me/pull/1803))
- Fixed a bug where entries with Link fields were saved on every import, even when unchanged. ([#1798](https://github.com/craftcms/feed-me/issues/1798), [#1807](https://github.com/craftcms/feed-me/pull/1807))
- Fixed an error that occurred when an element’s sub-field was mapped to a node that wasn’t in the feed. ([#1799](https://github.com/craftcms/feed-me/pull/1799))
- Fixed a bug where element sub-fields in Matrix blocks could get their values from a different block. ([#1783](https://github.com/craftcms/feed-me/pull/1783))
- Fixed an error that occurred when importing Matrix entries that only had attributes mapped. ([#1786](https://github.com/craftcms/feed-me/pull/1786)) 
- Fixed a bug where Link fields in Matrix fields within Content Block fields weren’t imported. ([#1803](https://github.com/craftcms/feed-me/pull/1803))
- Fixed a bug where Link fields on Commerce variants weren’t imported. ([#1803](https://github.com/craftcms/feed-me/pull/1803))
- Fixed a bug where entries and Commerce products that were added to a feed’s target site weren’t getting that site’s default status. ([#1787](https://github.com/craftcms/feed-me/issues/1787), [#1788](https://github.com/craftcms/feed-me/pull/1788))
- Fixed errors that occurred when importing dates, parents, authors, or assets that were mapped without a date format, match type, or conflict strategy. ([#1655](https://github.com/craftcms/feed-me/issues/1655), [#1656](https://github.com/craftcms/feed-me/pull/1656))

## 6.19.0 - 2026-11-25

- Added Craft CMS 6 compatibility, via the `craftcms/yii2-adapter` package. ([#1731](https://github.com/craftcms/feed-me/pull/1731))
- Fixed a bug where saving a feed without an import strategy failed without saying why. ([#1731](https://github.com/craftcms/feed-me/pull/1731))

## 6.18.0 - 2026-11-24

> [!WARNING]
> Remote assets are now downloaded using Guzzle by default.
> See [Configuration > Configuration options](https://docs.craftcms.com/feed-me/v6/get-started/configuration.html#configuration-options) for more details.

- Added translations for Arabic, Chinese, Croatian, Czech, Danish, Dutch, English (UK), French, French (Canada), German, German (Switzerland), Greek, Hebrew, Hungarian, Icelandic, Indonesian, Italian, Japanese, Korean, Kyrgyz, Norwegian Bokmål, Norwegian Nynorsk, Persian, Polish, Portuguese, Russian, Slovak, Spanish, Swedish, Thai, Turkish, Ukrainian, and Welsh. ([#1792](https://github.com/craftcms/feed-me/pull/1792))
- Remote asset downloads now always use Guzzle’s curl handler, even when a custom handler is configured.
- Remote assets are no longer decompressed when downloaded.
- Remote asset downloads now only send credentials from `clientOptions` and `config/guzzle.php` when the asset is on the same origin as the feed URL.
- Remote asset downloads that return an empty response are now treated as failed.
- Deprecated the `assetDownloadCurl` and `assetDownloadGuzzle` config settings.
- Remote asset downloads that use `fopen()` now log a deprecation warning.
- Fixed a bug where a failed asset download could be imported as the asset on subsequent feed runs.
- Fixed a bug where element type names, option labels, and some messages were always shown in English. ([#1792](https://github.com/craftcms/feed-me/pull/1792))
- Fixed a bug where feed names and the plugin name were translated with the `feed-me` category instead of `site`. ([#1792](https://github.com/craftcms/feed-me/pull/1792))
- Fixed a bug where feed import job descriptions were shown in the language of the user who started the import. ([#1792](https://github.com/craftcms/feed-me/pull/1792))
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SSRF vulnerability. (GHSA-mcxq-jpmm-57v9)

## 6.17.0 - 2026-10-27

- Added support for importing into Mapbox Address fields. ([#1774](https://github.com/craftcms/feed-me/pull/1774))
- Added the ability to match SolSpace Calendar Events by custom fields. ([#1772](https://github.com/craftcms/feed-me/pull/1772))
- Fixed an “Integrity Constraint Violation” database error that could occur when importing new elements with nested content. ([#1773](https://github.com/craftcms/feed-me/issues/1773)) 

## 6.16.2 2026-10-26

- Fixed a bug where Link field mappings saved before Feed Me 6.15.0 were ignored. ([#1766](https://github.com/craftcms/feed-me/issues/1766))
- Fixed a bug where values that don’t parse to a string could no longer be used as unique identifiers, as of 6.15.0. ([#1767](https://github.com/craftcms/feed-me/issues/1767))

## 6.16.1 2026-10-11

- Fixed [medium-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SSRF vulnerabilities. (GHSA-g2p2-gwh8-c64r, GHSA-g8mg-7c85-qg77)

## 6.16.0 2026-10-11

> [!WARNING]
> Feed and asset URLs that resolve to private IP addresses are now rejected, unless their hostname is listed in the `allowedPrivateHosts` config setting.
> See [Configuration > Example `allowedPrivateHosts`](https://docs.craftcms.com/feed-me/v6/get-started/configuration.html#example-allowedprivatehosts) on how to do that.

- Fixed a [medium-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SSRF vulnerability. (GHSA-v533-4rcx-hc48)
- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) missing authorization vulnerability. (GHSA-jq8j-33m8-2rhx)

## 6.15.2 - 2026-09-15

- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. (GHSA-h39w-mqrj-63wh)

## 6.15.1 - 2026-08-28

- Fixed a bug where importing into an assets field that doesn’t have “All volumes” selected and doesn’t restrict uploads to a single location would throw an error. ([#1764](https://github.com/craftcms/feed-me/pull/1764))

## 6.15.0 - 2026-08-25

- Added support for importing into Craft’s native Link field. ([#1757](https://github.com/craftcms/feed-me/pull/1757))
- Removed the Feed Me specific “Clear pending job queue” utility. ([#1759](https://github.com/craftcms/feed-me/pull/1759))
- Fixed a bug where importing into an Asset field by ID only searched the default upload volume, not all volumes the field has access to. ([#1755](https://github.com/craftcms/feed-me/pull/1755))
- Fixed a bug where entries created via the Entries field mapping might not get a Post Date set under specific circumstances. ([#1755](https://github.com/craftcms/feed-me/pull/1755))
- Fixed a bug where a “No stock value was present” error was logged for Commerce Product variants even when the Stock field was set to “Don’t import”. ([#1760](https://github.com/craftcms/feed-me/pull/1760))
- Fixed a bug where users trying to use a URL field as a unique identifier would get an error since Craft 5.4.10.1. ([#1756](https://github.com/craftcms/feed-me/pull/1756))
- Fixed a bug where you couldn’t import text into a native alt field for an asset, but only via an Assets field and the sub-field mechanism. ([#1761](https://github.com/craftcms/feed-me/pull/1761))
- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SSRF vulnerability. (GHSA-wq63-9pmc-5mwx)

## 6.14.0 - 2026-07-08

- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) Remote Code Execution (RCE) vulnerability when the `parseTwig` config setting is enabled. (GHSA-r7f2-vrpq-8xhm)
- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SSRF vulnerability. (GHSA-xhcc-j4vq-7qvh)

## 6.13.0.1 - 2026-05-28

- Fixed changelog.

## 6.13.0 - 2026-05-27

- Feed Me now requires Craft 5.8.0+.
- Added the ability to import into a Content Block type field, including inside of a one-level deep Matrix field. ([#1711](https://github.com/craftcms/feed-me/pull/1711))
- Added the ability to map Commerce Products and Variants relation fields, so they work like other relation fields. ([#1736](https://github.com/craftcms/feed-me/pull/1736))
- You can now match Commerce Product values based on a default SKU. ([#1736](https://github.com/craftcms/feed-me/pull/1736))
- Improved the performance of importing relational fields in my scenarios. ([#1743](https://github.com/craftcms/feed-me/pull/1743))
- Feed logs now display the data and time in the user’s preferred timezone. ([#1744](https://github.com/craftcms/feed-me/pull/1744))
- Fixed a bug where importing addresses might fail if the address had an expected format. ([#1737](https://github.com/craftcms/feed-me/pull/1737))
- Fixed a bug where, if you queued up multiple feeds and one of them didn’t have any data, the feeds after it wouldn’t get processed. ([#1738](https://github.com/craftcms/feed-me/pull/1738))
- Fixed a bug where feed logging would get the previous feed’s name under certain circumstances. ([#1738](https://github.com/craftcms/feed-me/pull/1738))
- Fixed a bug where importing assets could apply metadata to the incorrect assets in the feed are URLs, or they are base64 encoded data. ([#1739](https://github.com/craftcms/feed-me/pull/1739))
- Fixed a bug where importing custom fields on an Address might not be imported. ([#1741](https://github.com/craftcms/feed-me/pull/1741))
- Fixes a bug where importing into an Entries field with `maintainHierarchy` enabled would lose previously found entries if they existed on a site other than the current one. ([#1742](https://github.com/craftcms/feed-me/pull/1742))

## 6.12.0 - 2026-05-20

- Added the `allowPathInPaginationUrl` config setting. ([#1710](https://github.com/craftcms/feed-me/pull/1710))
- Fixed a bug where imported entries weren’t getting post dates on Craft 5.10+. ([#1735](https://github.com/craftcms/feed-me/issues/1735))
- Fixed a bug where new assets could be created when “Replace existing asset” was selected for an Assets field. ([#1704](https://github.com/craftcms/feed-me/issues/1704)) 
- Fixed a bug where some nested Matrix entries weren’t getting imported. ([#1707](https://github.com/craftcms/feed-me/issues/1707)) 

## 6.11.0 - 2025-10-30

- Multiple feeds queued via a single CLI command are now processed sequentially, even if they’re batched. ([#1695](https://github.com/craftcms/feed-me/issues/1695))
- Feed Me CLI commands now support Craft’s `--isolated` flag to ensure they execute in one environment in a multi-compute setup. ([#1676](https://github.com/craftcms/feed-me/issues/1676))
- Fixed a PHP error that could occur on the field mapping screen if you have a feed that references an asset as a default value for an asset field, and that asset was deleted. ([#1699](https://github.com/craftcms/feed-me/pull/1699))
- Fixed a bug where section names that had characters like `&` in them were getting double encoded. ([#1693](https://github.com/craftcms/feed-me/pull/1693))

## 6.10.2 - 2025-10-23

- Fixed an error that could occur when setting up mappings if a field had been deleted, but not removed from the field layout. ([#1687](https://github.com/craftcms/feed-me/pull/1687))
- Fixed a bug where some imported assets would end up with a double file extension. ([#1688](https://github.com/craftcms/feed-me/pull/1688))
- Fixed a bug where `setEmptyValues` wasn’t being respected for Matrix Blocks in some scenarios. ([#1689](https://github.com/craftcms/feed-me/pull/1689))

## 6.10.1 - 2025-08-27

- Fixed a PHP error that would occur on the feed mapping page on some installations. ([#1678](https://github.com/craftcms/feed-me/pull/1678))
- Fixed a PHP error that could occur on the feed mapping page when processing an entry type that has an entries field linked to a single. ([#1675](https://github.com/craftcms/feed-me/pull/1675))

## 6.10.0 - 2025-08-15

- Added support for importing into Craft’s native Alternative Text field for Assets. ([#1470](https://github.com/craftcms/feed-me/pull/1460))
- Added support for importing into Craft’s native Address field. ([#1470](https://github.com/craftcms/feed-me/pull/1460))
- Added the ability to map the Promotional Price when importing Commerce Products. ([#1665](https://github.com/craftcms/feed-me/pull/1665))
- Added `craft\feedme\base\Field::populateNativeFields()`.
- Added `craft\feedme\events\RegisterFeedMeFieldsEvent::$nativeFields`.
- Added `craft\feedme\fieldlayoutelements\addresses\AddressField`.
- Added `craft\feedme\fieldlayoutelements\addresses\FullNameField`.
- Added `craft\feedme\fieldlayoutelements\addresses\LatLongField`.
- Added `craft\feedme\fieldlayoutelements\assets\Alt`.
- Added `craft\feedme\fieldlayoutelements\users\Addresses`.
- Added `craft\feedme\services\Fields::EVENT_BEFORE_PARSE_NATIVE_FIELD`.
- Added `craft\feedme\services\Fields::EVENT_AFTER_PARSE_NATIVE_FIELD`.
- Added `craft\feedme\services\Fields::getRegisteredNativeField()`.
- Added `craft\feedme\services\Fields::getRegisteredNativeFields()`.
- Added `craft\feedme\services\Fields::parseNativeField()`.
- Fixed a bug where you could not import Commerce Variant data into a field that specified Product Type sources. ([#1652](https://github.com/craftcms/feed-me/pull/1652))
- Fixed a bug where feed data could differ when running the feed with debugging enabled. ([#1670](https://github.com/craftcms/feed-me/pull/1670))
- Fixed a PHP error that could occur when importing an array of elements into a related field when using the Debug option. ([#1667](https://github.com/craftcms/feed-me/pull/1667))

## 6.9.0 - 2025-08-10

- Added a `Process::EVENT_COMPARE_CONTENT` to give plugins a chance to manipulate feed data before any content comparison is done. ([#1623](https://github.com/craftcms/feed-me/pull/1623))
- Added support for importing custom options to the Radio Buttons and Checkboxes field types. ([#1658](https://github.com/craftcms/feed-me/pull/1658))
- Fixed an error that could occur when running a feed with nothing to process. ([#1611](https://github.com/craftcms/feed-me/pull/1611))
- Fixed a bug where duplicate users could get created when importing entry authors with a matching email address. ([#1612](https://github.com/craftcms/feed-me/pull/1612))
- Fixed a bug where importing into a Matrix field with “Use default value” selected, subfields could use the default value in certain scenarios. ([#1613](https://github.com/craftcms/feed-me/pull/1613))
- Fixed a bug that could occur on PostgreSQL when using the `setEmptyValues` feed setting. ([#1620](https://github.com/craftcms/feed-me/pull/1620))
- Fixed a bug that could occur when saving empty ("") values if `compareContent` and “Set Empty Values” were both enabled. ([#1621](https://github.com/craftcms/feed-me/pull/1621))
- Fixed a bug that could occur when importing into a Matrix field with no blocks. ([#1622](https://github.com/craftcms/feed-me/pull/1622))
- Fixed a bug that would happen when matching elements on the keywords `and` and `or`. ([#1629](https://github.com/craftcms/feed-me/pull/1629))
- Fixes a bug where importing _only_ a title for a Matrix entry would result in that nested entry not being imported. ([#1630](https://github.com/craftcms/feed-me/pull/1630))
- Fixed a bug where custom Guzzle configuration would not be respected when processing a feed. ([#1647](https://github.com/craftcms/feed-me/pull/1647))
- Fixed an issue that could occur when running garbage collection before importing a feed when using PostgreSQL. ([#1632](https://github.com/craftcms/feed-me/pull/1632))
- Fixed a regression that happened in 5.3.0 where imports into relational field would not remove existing relations if it was required. ([#1623](https://github.com/craftcms/feed-me/pull/1623))
- Fixed a regression where `EVENT_BEFORE_PROCESS_FEED` was called once per batch and not once per page. ([#1628](https://github.com/craftcms/feed-me/pull/1628))
- Fixed a regression where the feed name prefix was no longer showing up in the Logs tab in the Control Panel. ([#1660](https://github.com/craftcms/feed-me/pull/1660))

## 6.8.0 - 2025-03-14
- 
- Added support for Craft’s batched queue jobs, so that long-running feeds can be processed in batches. ([#1598](https://github.com/craftcms/feed-me/pull/1598))
- Improved support for importing into Time fields. ([#1595](https://github.com/craftcms/feed-me/pull/1595))
- Fixed a PHP error that could occur with some plugins that were installed, but Feed Me doesn't support. ([#1596](https://github.com/craftcms/feed-me/pull/1596))
- Fixed a bug where that could occur that would prevent importing Commerce Variants. ([#1605](https://github.com/craftcms/feed-me/pull/1605))

## 6.7.0 - 2025-01-07

- Feed Me now requires Craft CMS 5.6.0 or later.
- Added support for viewing read-only settings on environments where `allowAdminChanges` is disabled. ([#1592](https://github.com/craftcms/feed-me/issues/1592))
- Improved the experience of mapping relational fields with individual field instances in Craft 5. ([#1585](https://github.com/craftcms/feed-me/issues/1585))
- Feed Me settings are now only available to admins and when `allowAdminChanges` is set to `true`. ([#1581](https://github.com/craftcms/feed-me/pull/1581))
- Added support for Craft [Time](https://craftcms.com/docs/5.x/reference/field-types/time.html) fields. ([#1593](https://github.com/craftcms/feed-me/pull/1593))
- Added support for `formatted` and `raw` subfields in the Google Maps plugin. ([#1587](https://github.com/craftcms/feed-me/pull/1587))
- Fixed a bug where excessive logs would be generated in the Feed Me logs table in the database. ([#1594](https://github.com/craftcms/feed-me/pull/1594))
- Fixed a bug where empty values were not respected for inner-element fields when `setEmptyValues` is set to `true`. ([#1590](https://github.com/craftcms/feed-me/pull/1590))
- Fixed a bug where values with an empty string would not be treated as empty if `setEmtpyValues` is set to `true`. ([#1591](https://github.com/craftcms/feed-me/pull/1591))

## 6.6.1 - 2024-12-01

- Fixed a PHP error that could occur if you did not have Commerce installed when running a feed. ([#1556](https://github.com/craftcms/feed-me/issues/1556)) 

## 6.6.0 - 2024-11-26

- Added the `assetDownloadGuzzle` config setting which defaults to `false`. When it is set to `true`, Feed Me will use Guzzle to download assets instead curl directly. ([#1549](https://github.com/craftcms/feed-me/pull/1549))
- Imported Commerce Products now add a single Catalog Pricing job to the queue after an import, instead of one per Product. ([#1547](https://github.com/craftcms/feed-me/pull/1547))
- Fixed a bug where importing matching Categories could go awry if the source of the field is set to a group and not a custom source. ([#1550](https://github.com/craftcms/feed-me/pull/1550))
- Fixed a bug when importing Category fields that started with the string `not`. ([#1551](https://github.com/craftcms/feed-me/pull/1551))

## 6.5.0 - 2024-10-15

- Added support for propagating Commerce Products and Variants in multi-site installs. ([#1531](https://github.com/craftcms/feed-me/pull/1531))
- When duplicating a feed, a new passkey is generated instead of using the passkey on the original feed. ([#1534](https://github.com/craftcms/feed-me/pull/1534))

## 6.4.1 - 2024-10-09

- Fixed a PHP error that would occur when importing Products that had new Variants. ([#1528](https://github.com/craftcms/feed-me/pull/1528))
- Fixed a bug where Lightswitch fields would not import correctly when nested in a Matrix or Super Table field. ([#1529](https://github.com/craftcms/feed-me/pull/1529))
- Fixed a bug where Commerce Variant attributes were not respecting the `parseTwig` config setting. ([#1326](https://github.com/craftcms/feed-me/pull/1326))

## 6.4.0 - 2024-09-25

- Added support for importing into relational fields that have custom sources selected. ([#1504](https://github.com/craftcms/feed-me/pull/1504))
- Fixed a bug that could occur when uploading files to an Assets field from an external URL and a new filename is provided, but we can't determine the remote file's extension. ([#1506](https://github.com/craftcms/feed-me/pull/1506))
- Fixed a bug where the fields available to map within a given Entries field could not match the fields from that Entry type's field layout. ([#1503](https://github.com/craftcms/feed-me/pull/1503))
- Fixed a bug where you could not import an Asset field into a Matrix field if it had a dynamic subpath set. ([#1501](https://github.com/craftcms/feed-me/pull/1501))
- Fixed a bug where the stock was not updating when importing Product Variants. ([#1490](https://github.com/craftcms/feed-me/pull/1490))

## 6.3.0 - 2024-08-14

- Added a `feed-me/logs/clear` console command to clear database logs.
- Fixed a bug where the logs table would not load with a large number of logs.

## 6.2.2 - 2024-08-14

- Fixed a bug where un-redacted environment variables were being logged to the database. ([#1491](https://github.com/craftcms/feed-me/issues/1491))

## 6.2.1 - 2024-07-18

- Fixed a PHP error that could occur when importing Assets that had a missing filename. ([#1481](https://github.com/craftcms/feed-me/pull/1481))
- Fixed a bug that could occur when importing into a Dropdown field that did not support empty strings as a value and the feed had an empty string. ([#1484](https://github.com/craftcms/feed-me/pull/1484))

## 6.2.0 - 2024-07-09

> [!WARNING]
> - After updating, you will need to re-map and re-save any feeds that use a Matrix field with a nested complex fields (Google Maps, Table, etc.).
> - Feed Me now logs to the database by default.
>   - This may lead to an increase in database size if logs are not cleared. To customize this behavior, see [Customizing Logs](README.md#customizing-logs).
>   - Consider configuring the `logging` setting to `'error'` to reduce logs.

- Fixed a bug where complex fields (Google Maps, Table, etc.) would not import correctly when nested inside of a Matrix field. ([#1475](https://github.com/craftcms/feed-me/pull/1475))
- Fixed a PHP error that could occur when importing Entries or Categories with “Default Author” set on the feed mapping. ([#1476](https://github.com/craftcms/feed-me/pull/1476))
- Fixed a bug where simple value comparisons would fail if the value you were checking against was missing. ([#1473](https://github.com/craftcms/feed-me/pull/1473))
- Fixed a bug where assets imported into a Matrix field with “Use this filename for assets created from URL” set would duplicate the first asset across all Matrix blocks. ([#1472](https://github.com/craftcms/feed-me/pull/1472))
- Fixed a bug where the “Disable missing elements globally” setting was only working for the primary site. ([#1474](https://github.com/craftcms/feed-me/pull/1474))
- Fixed an error that would occur when running a feed with the backup database setting enabled, when Craft's `backupCommand` was set to false. ([#1461](https://github.com/craftcms/feed-me/pull/1461))
- Logs now use the default log component, and are stored in the database. [#1344](https://github.com/craftcms/feed-me/issues/1344)

## 6.1.0 - 2024-05-26

- Added Craft Commerce 5 compatibility. ([#1448](https://github.com/craftcms/feed-me/pull/1448/))
- You can now match elements in a feed via their Asset IDs, instead of just the filename. ([#1327](https://github.com/craftcms/feed-me/pull/1327))
- Fixed a PHP error that could occur when importing multiple values into a relational field in some scenarios. ([#1436](https://github.com/craftcms/feed-me/pull/1436))
- Fixed a SQL error that could occur when matching elements on a custom field. ([#1437](https://github.com/craftcms/feed-me/pull/1437))
- Fixed a bug where mapping a relational field that has the “maintain hierarchy” setting enabled would give false positives when comparing the contents of the field. ([#1442](https://github.com/craftcms/feed-me/pull/1442))
- Fixed a bug that could occur when importing numeric values into a multi-select field.  ([#1444](https://github.com/craftcms/feed-me/pull/1444))
- Fixed a bug where a feed’s title could leak when processing a direct feed and there was a validation error. ([#1445](https://github.com/craftcms/feed-me/pull/1445))
- Fixed a bug where Date fields could cause false positives when comparing their values. ([#1447](https://github.com/craftcms/feed-me/pull/1447))
- Fixed a PHP error that could occur when matching feed nodes against element IDs. ([#1440](https://github.com/craftcms/feed-me/pull/1440))
- Fixed a bug when importing into a Matrix field with only a title and no custom fields. ([#1452](https://github.com/craftcms/feed-me/pull/1452))
- Fixed a MySQL error that could occur when you have a _lot_ of field mapping data. ([#1446](https://github.com/craftcms/feed-me/pull/1446))

## 6.0.1 - 2024-05-01

- Fixed a PHP error that would occur when importing Assets ([#1427](https://github.com/craftcms/feed-me/pull/1427))
- Fixed a PHP error that could occur when importing into an entry type with a hidden title attribute. ([#1423](https://github.com/craftcms/feed-me/pull/1423))

## 6.0.0 - 2024-03-19

- Feed Me now requires Craft CMS 5.0.0-beta.2 or later.
- Added support for importing into Icon fields.
