<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Select twin of test_reverse_mm's `articles_mm_grp`: same MM table, read from the opposite side.
$GLOBALS['TCA']['tx_myext_domain_model_color']['columns']['articles_mm_sel'] = [
    'label'  => 'Articles (select, MM, opposite side)',
    'config' => [
        'type'              => 'select',
        'renderType'        => 'selectMultipleSideBySide',
        'foreign_table'     => 'tx_myext_domain_model_article',
        'MM'                => 'tx_myext_article_colors_mm',
        'MM_opposite_field' => 'related_colors_mm_grp',
        'maxitems'          => 99999,
    ],
];
