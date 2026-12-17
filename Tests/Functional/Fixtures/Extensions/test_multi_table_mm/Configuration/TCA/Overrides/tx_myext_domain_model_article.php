<?php

declare(strict_types=1);

defined('TYPO3') or die();

// A group over several tables stored in an MM table: the local field holds the relation count.
$GLOBALS['TCA']['tx_myext_domain_model_article']['columns']['related_items_mm'] = [
    'label'  => 'Related items (MM)',
    'config' => [
        'type'    => 'group',
        'allowed' => 'tx_myext_domain_model_article,tx_myext_domain_model_color',
        'MM'      => 'tx_testmultitablemm_article_items_mm',
    ],
];

// A wildcard group without MM, which the API does not support.
$GLOBALS['TCA']['tx_myext_domain_model_article']['columns']['related_any'] = [
    'label'  => 'Related records of any table',
    'config' => [
        'type'    => 'group',
        'allowed' => '*',
    ],
];
