<?php

declare(strict_types=1);

return [
    'ctrl' => [
        'title' => 'Preview tag',
        'label' => 'title',
        'delete' => 'deleted',
        'versioningWS' => true,
        'enablecolumns' => [
            'disabled' => 'hidden',
        ],
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'columns' => [
        'hidden' => [
            'label' => 'Hidden',
            'config' => ['type' => 'check'],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input'],
        ],
        'items' => [
            'label' => 'Items',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'foreign_table' => 'tx_testpreview_item',
                'MM' => 'tx_testpreview_item_tag_mm',
                'MM_opposite_field' => 'tags',
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, items, hidden'],
    ],
];
