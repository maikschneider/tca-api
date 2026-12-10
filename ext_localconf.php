<?php

declare(strict_types=1);

// ── API response cache ──────────────────────────────────────────────────────
// In the group "pages", cache:flush empties the cache (it only flushes groups some cache declares) and
// DataHandler flushes the tags of changed records, as it does for the page cache.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['tca_api']['groups'] ??= ['pages'];
