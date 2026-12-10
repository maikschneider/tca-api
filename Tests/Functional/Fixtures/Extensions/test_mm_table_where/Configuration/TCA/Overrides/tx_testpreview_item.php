<?php

declare(strict_types=1);

defined('TYPO3') or die();

$GLOBALS['TCA']['tx_testpreview_item']['columns']['tags']['config']['MM_table_where']
    = '{#sorting} < 100 AND {#uid_local} = ###THIS_UID###';
