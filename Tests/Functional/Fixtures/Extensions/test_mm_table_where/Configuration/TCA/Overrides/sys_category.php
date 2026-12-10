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
        // The marker inside a subquery still stands for the record the relation is read for.
        'MM_table_where'   => '{#sorting} < 100 AND {#uid_local} = ###THIS_UID###'
            . ' AND NOT EXISTS (SELECT 1 FROM {#sys_category_record_mm} {#other}'
            . ' WHERE {#other}.{#uid_local} = ###THIS_UID### AND {#other}.{#fieldname} = \'other_categories\')',
    ],
];
