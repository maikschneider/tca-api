<?php

declare(strict_types=1);

defined('TYPO3') or die();

// A table-qualified column: the MM table must be addressable by its own name.
$GLOBALS['TCA']['tx_myext_domain_model_article']['columns']['related_colors_mm_grp']['config']['MM_table_where']
    = '{#tx_myext_article_colors_mm}.{#sorting} < 100 AND {#uid_local} = ###THIS_UID###';

// sys_category_record_mm holds a row per field: only the row of this field counts.
$GLOBALS['TCA']['tx_myext_domain_model_article']['columns']['categories']['config']['MM_table_where']
    = '{#sorting_foreign} < 100';
