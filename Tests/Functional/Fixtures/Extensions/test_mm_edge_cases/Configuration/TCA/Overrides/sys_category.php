<?php

declare(strict_types=1);

defined('TYPO3') or die();

// The owning side of the category MM table as a select limited to articles, next to core's polymorphic `items` group.
$GLOBALS['TCA']['sys_category']['columns']['articles_sel'] = [
    'label'  => 'Articles (select, MM, owning side)',
    'config' => [
        'type'             => 'select',
        'renderType'       => 'selectMultipleSideBySide',
        'foreign_table'    => 'tx_myext_domain_model_article',
        'MM'               => 'sys_category_record_mm',
        'MM_match_fields'  => [
            'tablenames' => 'tx_myext_domain_model_article',
            'fieldname'  => 'categories',
        ],
        'MM_oppositeUsage' => [
            'tx_myext_domain_model_article' => ['categories'],
        ],
        'maxitems' => 99999,
    ],
];
