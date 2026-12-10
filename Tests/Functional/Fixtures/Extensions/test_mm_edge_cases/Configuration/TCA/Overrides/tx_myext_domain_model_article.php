<?php

declare(strict_types=1);

defined('TYPO3') or die();

$GLOBALS['TCA']['tx_myext_domain_model_article']['columns'] += [
    'related_articles_mm' => [
        'label'  => 'Related articles (self-referential MM)',
        'config' => [
            'type'    => 'group',
            'allowed' => 'tx_myext_domain_model_article',
            'MM'      => 'tx_testmmedge_article_article_mm',
        ],
    ],
    'referencing_articles_mm' => [
        'label'  => 'Referencing articles (self-referential MM, opposite side)',
        'config' => [
            'type'              => 'group',
            'allowed'           => 'tx_myext_domain_model_article',
            'MM'                => 'tx_testmmedge_article_article_mm',
            'MM_opposite_field' => 'related_articles_mm',
        ],
    ],
    // What TcaPreparation turns the type=category column `categories` into, spelled out.
    'categories_select' => [
        'label'  => 'Categories',
        'config' => [
            'type'              => 'select',
            'renderType'        => 'selectTree',
            'foreign_table'     => 'sys_category',
            'foreign_table_where' => ' AND {#sys_category}.{#sys_language_uid} IN (-1, 0)',
            'MM'                => 'sys_category_record_mm',
            'MM_opposite_field' => 'items',
            'MM_match_fields'   => [
                'tablenames' => 'tx_myext_domain_model_article',
                'fieldname'  => 'categories_select',
            ],
            'size'       => 20,
            'maxitems'   => 99999,
            'default'    => 0,
            'treeConfig' => [
                'parentField' => 'parent',
                'appearance'  => ['expandAll' => true, 'showHeader' => true],
            ],
        ],
    ],
];
