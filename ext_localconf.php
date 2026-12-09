<?php

declare(strict_types=1);

use MaikSchneider\TcaApi\Cache\CacheInvalidationHook;

// ── API response cache ──────────────────────────────────────────────────────
// cache:flush only flushes groups some cache declares, never the implicit default group "all".
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['tca_api']['groups'] ??= ['pages'];

$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['clearCachePostProc']['tca_api']
    = CacheInvalidationHook::class . '->clearCachePostProc';
