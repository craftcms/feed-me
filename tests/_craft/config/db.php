<?php

use craft\config\DbConfig;

/**
 * Database Configuration
 *
 * The test database is set with CRAFT_DB_* variables in tests/_craft/.env, which Craft reads directly.
 * They must be CRAFT_DB_* (not DB_*) so they overwrite DDEV's CRAFT_DB_* values, which point at the main database.
 */
return DbConfig::create();
