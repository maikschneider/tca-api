<?php

declare(strict_types=1);

defined('TYPO3') or die();

$GLOBALS['TCA']['tx_myext_domain_model_color']['columns']['articles_mm_grp'] = [
    'label'  => 'Articles (group, MM, opposite side)',
    'config' => [
        'type'              => 'group',
        'allowed'           => 'tx_myext_domain_model_article',
        'MM'                => 'tx_myext_article_colors_mm',
        'MM_opposite_field' => 'related_colors_mm_grp',
    ],
];
