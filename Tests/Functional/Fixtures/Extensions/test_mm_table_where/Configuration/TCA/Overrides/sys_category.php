<?php

declare(strict_types=1);

defined('TYPO3') or die();

$GLOBALS['TCA']['sys_category']['columns']['items'] = [
    'label'  => 'Items',
    'config' => [
        'type'             => 'group',
        'allowed'          => '*',
        'MM'               => 'sys_category_record_mm',
        'MM_oppositeUsage' => [
            'tx_myext_domain_model_article' => ['categories'],
        ],
        'MM_table_where'   => '{#sorting} < 100 AND {#uid_local} = ###THIS_UID###',
    ],
];
