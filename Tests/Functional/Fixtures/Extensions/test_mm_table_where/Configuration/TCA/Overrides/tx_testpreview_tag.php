<?php

declare(strict_types=1);

defined('TYPO3') or die();

// `sorting` is a column of the related item table too: the clause addresses the MM table.
$GLOBALS['TCA']['tx_testpreview_tag']['columns']['items']['config']['MM_table_where']
    = '{#sorting} < 100 AND {#sorting_foreign} < 100 AND {#uid_foreign} = ###THIS_UID###';
