<?php

declare(strict_types=1);

defined('TYPO3') or die();

$GLOBALS['TCA']['tx_myext_domain_model_article']['columns']['teaser'] = [
    'label' => 'Teaser',
    'config' => [
        'type' => 'text',
        'enableRichtext' => true,
    ],
];
$GLOBALS['TCA']['tx_myext_domain_model_article']['columns']['plain_notes'] = [
    'label' => 'Plain notes',
    'config' => [
        'type' => 'text',
    ],
];
